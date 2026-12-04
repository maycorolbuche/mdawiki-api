<?php
declare(strict_types=1);

namespace MDAWiki;

final class NormalizedPages
{
    public function __construct(private Database $db, private Accounts $accounts, private WikiRenderer $renderer, private ?WikiMail $notifications = null)
    {
    }

    private function page(string $slug, bool $lock = false, bool $allowMissing = false): ?array
    {
        $page = NormalizedPageRepository::lookup($this->db, $slug, $lock);
        if (!$page && $allowMissing) {
            return null;
        }
        if (!$page || $page['kind'] === 'system') {
            throw new HttpError(404, 'not_found', 'Página não encontrada.');
        }
        if ($page['kind'] === 'image') {
            throw new HttpError(501, 'image_editor_unavailable', 'O editor de imagens ainda está em migração.');
        }
        return $page;
    }

    private function version(?array $page): string
    {
        return $page === null ? '' : hash('sha256', serialize([$page['id'], $page['title'], $page['source'], $page['source_format'], $page['updated_at'], $page['updated_by'],
            array_column((new PageRelations($this->db))->categories((int) $page['id']), 'id'),
            (new PageTemplates($this->db))->load((int) $page['id']),
            (new PageRedirects($this->db))->destination((int) $page['id'])['id'] ?? null]));
    }

    private function editorAccount(): array
    {
        $user = $this->accounts->current(true);
        if (!in_array($user['role'] ?? null, ['user', 'admin'], true)) {
            throw new HttpError(403, 'permission_denied', 'Você não tem permissão para alterar páginas.');
        }
        return $user;
    }

    public function editor(string $slug): array
    {
        $this->editorAccount();
        $page = $this->page($slug, allowMissing: true);
        $options = $this->db->rows("SELECT p.slug, COALESCE(p.title, p.slug) AS title
            FROM pages p WHERE p.is_searchable = 1 AND p.kind NOT IN ('image', 'system')
            AND EXISTS (SELECT 1 FROM page_categories c WHERE c.category_id = p.id)
            ORDER BY title, p.id");
        if ($page === null) {
            [$canonical] = $this->newPageAddress($slug);
            return ['slug' => $canonical, 'title' => str_replace(['-', '_'], ' ', $canonical), 'source' => '',
                'base_version' => '', 'format' => $this->newFormat(), 'exists' => false, 'media' => false,
                'categories' => [], 'category_options' => $options, 'templates' => [], 'redirect_slug' => null];
        }
        $source = $page['source'] ?? '';
        $categories = (new PageRelations($this->db))->categories((int) $page['id']);
        $configured = array_fill_keys(array_map(
            static fn (array $category) => PageSlugs::fromTitle($category['slug'], '')[1], $categories), true);
        foreach ($page['source_format'] === 'wiki' ? WikiRenderer::legacyCategories($source) : [] as $category) {
            try {
                [, $identifier] = PageSlugs::fromTitle($category['slug'], '');
            } catch (\RuntimeException) {
                continue;
            }
            if (!isset($configured[$identifier])) {
                $categories[] = $category;
                $configured[$identifier] = true;
            }
        }
        $redirect = (new PageRedirects($this->db))->destination((int) $page['id']);
        return [
            'slug' => $page['slug'], 'title' => $page['title'], 'source' => $page['source_format'] === 'markdown' ? $source : WikiRenderer::withoutCategoryMarkup(
                $redirect ? PageRedirects::withoutMarkup($source) : $source),
            'redirect_slug' => $redirect['slug'] ?? ($page['source_format'] === 'wiki' ? PageRedirects::legacyDestination($source) : null),
            'categories' => $categories,
            'category_options' => $options,
            'templates' => (new PageTemplates($this->db))->load((int) $page['id']),
            'base_version' => $this->version($page), 'format' => $page['source_format'],
            'exists' => true, 'media' => false,
        ];
    }

    public function history(string $slug, int $before, ?int $revision = null): array
    {
        $user = $this->accounts->current(true);
        $page = $this->page($slug);
        if ($revision !== null) {
            $row = $this->db->one('SELECT rendered_html FROM page_revisions WHERE page_id = ? AND revision_number = ?
                AND COALESCE(access_level_id, 1) <= ? AND COALESCE(is_expired, 0) = 0',
                [$page['id'], $revision, max(1, (int) $user['NIVEL'])]);
            if (!$row) throw new HttpError(404, 'not_found', 'Revisão não encontrada.');
            return ['html' => $this->renderer->previewHtml($row['rendered_html'] ?? '')];
        }
        $rows = $this->db->rows('SELECT r.revision_number AS id, r.title, COALESCE(r.source, \'\') AS source,
            r.category_ids, r.templates, target.slug AS redirect_slug, r.created_at, COALESCE(NULLIF(u.display_name, \'\'), u.name) AS author, u.avatar_filename AS FOTO, CASE WHEN u.is_active = 1 THEN u.public_id END AS author_profile_id
            FROM page_revisions r LEFT JOIN users u ON u.id = r.created_by
            LEFT JOIN pages target ON target.id = r.redirect_target_id
            WHERE r.page_id = ? AND r.revision_number < ? AND COALESCE(r.access_level_id, 1) <= ?
            AND COALESCE(r.is_expired, 0) = 0 ORDER BY r.revision_number DESC LIMIT 51',
            [$page['id'], $before, max(1, (int) $user['NIVEL'])]);
        $visibleRows = array_slice($rows, 0, 50);
        $categoryIds = [];
        foreach ($visibleRows as &$row) {
            $row['category_ids'] = $row['category_ids'] === null
                ? null : json_decode($row['category_ids'], true, flags: JSON_THROW_ON_ERROR);
            array_push($categoryIds, ...($row['category_ids'] ?? []));
        }
        unset($row);
        $categoryNames = [];
        foreach (array_chunk(array_values(array_unique($categoryIds)), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $names = $this->db->rows("SELECT id, identifier AS `key`, COALESCE(title, slug) AS title
                FROM pages WHERE id IN ($placeholders)", $chunk);
            $categoryNames += array_column($names, null, 'id');
        }
        $revisions = array_map(function (array $row) use ($categoryNames): array {
            $row['author_photo'] = $this->accounts->profile($row)['photo'];
            $legacySource = MarkdownRevisionSource::legacySource($row['source']);
            $categories = [];
            if ($row['category_ids'] === null) {
                foreach (WikiRenderer::legacyCategories($legacySource ?? '') as $category) {
                    try {
                        [, $key] = PageSlugs::fromTitle($category['slug'], '');
                    } catch (\RuntimeException) {
                        $key = $category['id'];
                    }
                    $categories[$key] = ['key' => $key, 'title' => $category['title']];
                }
            } else {
                foreach ($row['category_ids'] as $id) {
                    $category = $categoryNames[$id] ?? ['key' => "deleted:$id", 'title' => "Categoria excluída (#$id)"];
                    $categories[$category['key']] = ['key' => $category['key'], 'title' => $category['title']];
                }
            }
            $row['categories'] = array_values($categories);
            $row['redirect_slug'] ??= PageRedirects::legacyDestination($legacySource ?? '');
            $row['templates'] = $row['templates'] === null ? [] : json_decode($row['templates'], true, flags: JSON_THROW_ON_ERROR);
            unset($row['FOTO'], $row['category_ids']);
            return $row;
        }, $visibleRows);
        return ['title' => $page['title'], 'revisions' => $revisions,
            'next_cursor' => count($rows) > 50 ? (int) end($revisions)['id'] : null,
            'base_version' => $this->version($page)];
    }

    public function preview(string $slug, array $body): array
    {
        $this->editorAccount();
        $page = $this->page($slug, allowMissing: true);
        $page ??= ['slug' => $this->newPageAddress($slug)[0]];
        $templates = array_key_exists('templates', $body) ? PageTemplates::validate($body['templates'])
            : (isset($page['id']) ? (new PageTemplates($this->db))->load((int) $page['id']) : []);
        $format = $this->editFormat($page, $body);
        $source = $body['source'] ?? null;
        $this->validateSource($source);
        if ($format === 'markdown') $source = $this->normalizeMarkdownLinks($source);
        $preview = $this->render($page, $source, $templates, $format);
        return ['html' => $this->renderer->previewHtml($preview['html'])];
    }

    private function newPageAddress(string $slug): array
    {
        if (str_contains($slug, '@')) {
            throw new HttpError(422, 'invalid_slug', 'Este endereço é reservado.');
        }
        try {
            [$canonical, $identifier] = PageSlugs::fromTitle($slug, '');
        } catch (\RuntimeException) {
            throw new HttpError(422, 'invalid_slug', 'Endereço de página inválido.');
        }
        if (mb_strlen($identifier) < 2 || mb_strlen($canonical) > 250 || mb_strlen($identifier) > 250) {
            throw new HttpError(422, 'invalid_slug', 'Endereço de página inválido.');
        }
        return [$canonical, $identifier];
    }

    private function insertPage(string $slug, array $user, string $now): array
    {
        [$canonical, $identifier] = $this->newPageAddress($slug);
        try {
            $this->db->run("INSERT INTO pages
                (identifier, slug, kind, is_searchable, view_count, created_by, created_at)
                VALUES (?, ?, 'article', 1, 0, ?, ?)",
                [$identifier, $canonical, $user['ID'], $now]);
        } catch (\PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
            throw new HttpError(409, 'edit_conflict', 'Este endereço já foi criado. Recarregue a página antes de salvar.');
        }
        return $this->page($canonical, true);
    }

    private function newFormat(): string
    {
        return $this->renderer->markdownForNewPages() ? 'markdown' : 'wiki';
    }

    private function editFormat(?array $page, array $body): string
    {
        // Old frontends send wiki source on creation. Existing pages use their stored format.
        $expected = $page['source_format'] ?? (array_key_exists('format', $body) ? $this->newFormat() : 'wiki');
        if (array_key_exists('format', $body) && $body['format'] !== $expected) {
            throw new HttpError(409, 'edit_conflict', 'O formato da página mudou. Recarregue o editor.');
        }
        if ($expected === 'markdown' && !array_key_exists('format', $body)) {
            throw new HttpError(409, 'edit_conflict', 'Recarregue com uma versão do editor que aceite Markdown.');
        }
        return $expected;
    }

    private function render(array $page, mixed $source, array $templates, string $format): array
    {
        $this->validateSource($source);
        if ($format === 'markdown') return $this->renderer->renderMarkdown($source, $page['slug'], $templates);
        return $this->renderer->render($source, $page['slug'], false, isset($page['id']) ? (int) $page['id'] : null, $templates);
    }

    private function normalizeMarkdownLinks(string $source): string
    {
        $slugs = [];
        return MarkdownSyntax::normalizeWikiLinks($source, function (string $name) use (&$slugs): string {
            if (isset($slugs[$name])) return $slugs[$name];
            try {
                [$slug] = PageSlugs::fromTitle($name, '');
            } catch (\RuntimeException $error) {
                throw new \InvalidArgumentException('Destino de link inválido.', previous: $error);
            }
            return $slugs[$name] = NormalizedPageRepository::lookup($this->db, $slug)['slug'] ?? $slug;
        });
    }

    private function validateSource(mixed $source): void
    {
        if (!is_string($source) || strlen($source) > 500000 || !mb_check_encoding($source, 'UTF-8')) {
            throw new HttpError(422, 'invalid_page', 'Conteúdo inválido (limite de 500 KB).');
        }
    }

    public function save(string $slug, array $body, ?int $restore = null, bool $rebuild = false): array
    {
        $user = $this->editorAccount();
        if ($rebuild && ($user['role'] ?? null) !== 'admin') {
            throw new HttpError(403, 'permission_denied', 'Acesso restrito a administradores.');
        }
        return $this->write($slug, $body, $restore, $rebuild, $user);
    }

    public function rebuildCache(string $slug, bool $migrateCategories = false): array
    {
        return $this->write($slug, [], null, true, ['NIVEL' => PHP_INT_MAX], $migrateCategories);
    }

    public function rebuildCacheIfStale(string $slug, string $cutoff): void
    {
        $this->write($slug, [], null, true, ['NIVEL' => PHP_INT_MAX], staleBefore: $cutoff);
    }

    private function write(string $slug, array $body, ?int $restore, bool $rebuild, array $user, bool $migrateCategories = false, ?string $staleBefore = null): array
    {
        $pdo = $this->db->pdo;
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) $pdo->beginTransaction();
        try {
            $creating = !$rebuild && $restore === null && ($body['base_version'] ?? null) === '';
            $page = $this->page($slug, !$creating, $creating);
            // Recheck under the row lock so concurrent readers do not rebuild the same article.
            if ($staleBefore !== null && (!(bool) $page['is_searchable']
                || ($page['rebuilt_at'] !== null && $page['rebuilt_at'] >= $staleBefore))) {
                if ($ownsTransaction) $pdo->commit();
                return [];
            }
            if (!$rebuild && (!is_string($body['base_version'] ?? null)
                || !hash_equals($this->version($page), $body['base_version']))) {
                throw new HttpError(409, 'edit_conflict', 'Outra edição foi salva. Recarregue a página antes de salvar.');
            }
            if ($restore !== null) {
                $revision = $this->db->one('SELECT title, COALESCE(source, \'\') AS source, category_ids, templates, redirect_target_id FROM page_revisions WHERE page_id = ?
                    AND revision_number = ? AND COALESCE(access_level_id, 1) <= ? AND COALESCE(is_expired, 0) = 0',
                    [$page['id'], $restore, (int) $user['NIVEL']]);
                if (!$revision) {
                    throw new HttpError(404, 'not_found', 'Revisão não encontrada.');
                }
                $body = $revision;
                $legacyRevision = MarkdownRevisionSource::legacySource($body['source']);
                $body['source'] = $legacyRevision ?? $body['source'];
            }
            $format = $rebuild ? $page['source_format']
                : ($restore !== null ? ($legacyRevision === null ? 'markdown' : 'wiki') : $this->editFormat($page, $body));
            $title = $rebuild ? $page['title'] : trim(is_string($body['title'] ?? null) ? $body['title'] : '');
            $source = $rebuild ? ($page['source'] ?? '') : ($body['source'] ?? null);
            if ($title === '' || mb_strlen($title ?? '') > 250) {
                throw new HttpError(422, 'invalid_page', 'Título inválido.');
            }
            $now = date('Y-m-d H:i:s');
            $new = $page === null;
            $page ??= $this->insertPage($slug, $user, $now);
            $last = $this->db->one('SELECT MAX(revision_number) AS revision
                FROM page_revisions WHERE page_id = ?', [$page['id']]);
            $number = (int) $last['revision'];
            $this->db->run('DELETE FROM page_rebuild_queue WHERE page_id = ?', [$page['id']]);
            $relations = new PageRelations($this->db);
            $currentIds = array_map('strval', array_column($relations->categories((int) $page['id']), 'id'));
            $this->validateSource($source);
            if ($format === 'markdown' && !$rebuild) $source = $this->normalizeMarkdownLinks($source);
            $legacyCategories = $format === 'wiki' ? WikiRenderer::legacyCategories($source) : [];
            $categoryIds = $currentIds;
            if ($restore !== null && $body['category_ids'] !== null) {
                $categoryIds = [];
                foreach (json_decode($body['category_ids'], true, flags: JSON_THROW_ON_ERROR) as $id) {
                    if ($this->db->one('SELECT id FROM pages WHERE id = ?', [$id])) {
                        $categoryIds[] = (string) $id;
                    }
                }
            } elseif (array_key_exists('categories', $body)) {
                $names = $body['categories'];
                if (!is_array($names) || !array_is_list($names)) {
                    throw new HttpError(422, 'invalid_category', 'Informe uma lista de categorias.');
                }
                foreach ($names as &$name) {
                    if (!is_string($name) || trim($name) === '' || !mb_check_encoding($name, 'UTF-8')
                        || mb_strlen($name) > 250 || preg_match('~[@/\x00-\x1f\x7f]~u', $name)) {
                        throw new HttpError(422, 'invalid_category', 'Informe um nome de categoria válido.');
                    }
                    $name = trim($name);
                }
                unset($name);
                $categoryIds = $relations->categoryIds($names);
            } elseif ($restore !== null || $legacyCategories !== []) {
                $categoryIds = $relations->categoryIds(array_column($legacyCategories, 'title'));
                if ($migrateCategories) {
                    $categoryIds = array_values(array_unique([...$currentIds, ...$categoryIds]));
                }
            }
            if ($format === 'wiki' && ($migrateCategories || $restore !== null || array_key_exists('categories', $body))) {
                $source = WikiRenderer::withoutCategoryMarkup($source);
            }
            if ($migrateCategories && $source !== ($page['source'] ?? '')) {
                $this->db->run('UPDATE pages SET source = ? WHERE id = ?', [$source, $page['id']]);
                $page['source'] = $source;
            }
            $templateStore = new PageTemplates($this->db);
            $currentTemplates = $templateStore->load((int) $page['id']);
            $templates = $currentTemplates;
            if ($restore !== null) {
                $templates = $body['templates'] === null ? []
                    : PageTemplates::validate(json_decode($body['templates'], true, flags: JSON_THROW_ON_ERROR), stored: true);
            } elseif (array_key_exists('templates', $body)) {
                $templates = PageTemplates::validate($body['templates']);
            }
            $redirects = new PageRedirects($this->db);
            $currentRedirect = $redirects->destination((int) $page['id']);
            $currentRedirectId = isset($currentRedirect['id']) ? (int) $currentRedirect['id'] : null;
            $redirectId = $currentRedirectId;
            $legacyRedirect = $format === 'wiki' ? PageRedirects::legacyDestination($source) : null;
            if ($restore !== null && $body['redirect_target_id'] !== null) {
                $stored = $this->db->one('SELECT slug FROM pages WHERE id = ?', [$body['redirect_target_id']]);
                if (!$stored) throw new HttpError(422, 'invalid_redirect', 'O destino desta revisão foi excluído.');
                $redirectId = $redirects->validate($stored['slug'], (int) $page['id']);
            } elseif (!$rebuild && array_key_exists('redirect_slug', $body)) {
                $redirectId = $redirects->validate($body['redirect_slug'], (int) $page['id']);
                if ($format === 'wiki') $source = PageRedirects::withoutMarkup($source);
            } elseif ($legacyRedirect !== null) {
                $legacyTarget = NormalizedPageRepository::lookup($this->db, $legacyRedirect);
                $redirectId = isset($legacyTarget['id']) && (int) $legacyTarget['id'] !== (int) $page['id'] ? (int) $legacyTarget['id'] : null;
            } elseif ($restore !== null || ($format === 'wiki' && PageRedirects::legacyDestination($page['source'] ?? '') !== null)) {
                $redirectId = null;
            }
            $rendered = $this->render($page, $source, $templates, $format);
            $rendered['redirect_id'] = $redirectId;
            $edited = !$rebuild && ($new || $title !== $page['title'] || $source !== ($page['source'] ?? '')
                || $format !== $page['source_format'] || $categoryIds !== $currentIds || $templates !== $currentTemplates || $redirectId !== $currentRedirectId);
            if ($edited) {
                $templateStore->save((int) $page['id'], $currentTemplates, $templates);
                $number++;
                $this->db->run('INSERT INTO page_revisions
                    (page_id, revision_number, slug, title, source, rendered_html, category_ids, templates, redirect_target_id,
                     is_searchable, access_level_id, created_by, is_expired, created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,?)',
                    [$page['id'], $number, $page['slug'], $title, $format === 'wiki' ? MarkdownRevisionSource::fromWiki($source) : $source, $rendered['html'], json_encode($categoryIds, JSON_THROW_ON_ERROR), PageTemplates::json($templates), $redirectId,
                     $page['is_searchable'], 1, $user['ID'], $now]);
                $this->db->run('UPDATE pages SET title = ?, source = ?, source_format = ?, updated_at = ?, updated_by = ? WHERE id = ?',
                    [$title, $source, $format, $now, $user['ID'], $page['id']]);
                (new Disambiguations($this->db))->syncPage((int) $page['id']);
                $page['title'] = $title;
                $page['source'] = $source;
                $page['source_format'] = $format;
                $page['updated_at'] = $now;
                $page['updated_by'] = $user['ID'];
            }
            $this->db->run('UPDATE pages SET rendered_html = ?, plain_text = ?, rebuilt_at = ? WHERE id = ?',
                [$rendered['html'], $rendered['text'], $now, $page['id']]);
            if ($new) $relations->resolveMissing((int) $page['id'], $page['identifier']);
            $relations->replace((int) $page['id'], $source, $rendered, $categoryIds);
            if ($page['rendered_html'] !== $rendered['html']) {
                $this->db->run('INSERT INTO page_rebuild_queue (page_id)
                    SELECT DISTINCT page_id FROM page_includes WHERE target_page_id = ? AND page_id <> ?
                    ON DUPLICATE KEY UPDATE queued_at = CURRENT_TIMESTAMP', [$page['id'], $page['id']]);
            }
            if ($ownsTransaction) $pdo->commit();
            if ($ownsTransaction && $edited) {
                $this->notifications?->event('page', $new ? 'new' : 'update', $title, $user,
                    ['Endereço' => $page['slug'], 'Conteúdo' => $source], path: '/' . rawurlencode($page['slug']));
            }
            return ['slug' => $page['slug'], 'revision' => $number, 'base_version' => $this->version($page)];
        } catch (\Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }
}
