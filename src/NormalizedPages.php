<?php
declare(strict_types=1);

namespace MDAWiki;

final class NormalizedPages
{
    public function __construct(private Database $db, private Accounts $accounts, private MarkdownRenderer $renderer, private ?WikiMail $notifications = null)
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
        return $page === null ? '' : hash('sha256', serialize([$page['id'], $page['title'], $page['source'], 'markdown', $page['updated_at'], $page['updated_by'],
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

    public function editorDestination(string $slug, mixed $title): array
    {
        $this->editorAccount();
        [$canonical, $identifier] = $this->titleAddress($title);
        [, $currentIdentifier] = $this->newPageAddress($slug);
        return ['slug' => $identifier === $currentIdentifier ? null : $canonical];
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
                'base_version' => '', 'format' => 'markdown', 'exists' => false, 'media' => false,
                'categories' => [], 'category_options' => $options, 'templates' => [], 'redirect_slug' => null];
        }
        $source = $page['source'] ?? '';
        $categories = (new PageRelations($this->db))->categories((int) $page['id']);
        $redirect = (new PageRedirects($this->db))->destination((int) $page['id']);
        return [
            'slug' => $page['slug'], 'title' => $page['title'], 'source' => $source,
            'redirect_slug' => $redirect['slug'] ?? null,
            'categories' => $categories,
            'category_options' => $options,
            'templates' => (new PageTemplates($this->db))->load((int) $page['id']),
            'base_version' => $this->version($page), 'format' => 'markdown',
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
            r.category_ids, r.templates, u.id AS author_id, target.slug AS redirect_slug, r.created_at, COALESCE(NULLIF(u.display_name, \'\'), u.name) AS author, u.avatar_filename AS FOTO, CASE WHEN u.is_active = 1 THEN u.public_id END AS author_profile_id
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
        $activeAuthors = (new Plus($this->db))->activeUsers(array_column($visibleRows, 'author_id'));
        $revisions = array_map(function (array $row) use ($categoryNames, $activeAuthors): array {
            $row['author_plus_active'] = isset($activeAuthors[(int) $row['author_id']]);
            $row['author_photo'] = $this->accounts->profile($row)['photo'];
            $categories = [];
            foreach ($row['category_ids'] ?? [] as $id) {
                $category = $categoryNames[$id] ?? ['key' => "deleted:$id", 'title' => "Categoria excluída (#$id)"];
                $categories[$category['key']] = ['key' => $category['key'], 'title' => $category['title']];
            }
            $row['categories'] = array_values($categories);
            $row['templates'] = $row['templates'] === null ? [] : json_decode($row['templates'], true, flags: JSON_THROW_ON_ERROR);
            unset($row['FOTO'], $row['category_ids'], $row['author_id']);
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
        $this->assertMarkdownFormat($body);
        $source = $body['source'] ?? null;
        $this->validateSource($source);
        $source = $this->normalizeMarkdownLinks($source);
        $preview = $this->renderer->render($source, $page['slug'], $templates);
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

    private function titleAddress(mixed $title): array
    {
        if (!is_string($title) || !mb_check_encoding($title, 'UTF-8') || mb_strlen(trim($title)) > 250) {
            throw new HttpError(422, 'invalid_page', 'Título inválido.');
        }
        try {
            [$slug, $identifier] = PageSlugs::fromTitle(trim($title), '');
        } catch (\RuntimeException) {
            throw new HttpError(422, 'invalid_page', 'Título inválido.');
        }
        return $this->newPageAddress($slug);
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

    private function renamePage(array $page, string $slug, string $identifier): array
    {
        $conflict = new HttpError(409, 'page_name_taken', 'Já existe uma página com esse nome.');
        if (NormalizedPageRepository::lookup($this->db, $slug) !== null) {
            throw $conflict;
        }
        try {
            $this->db->run('UPDATE pages SET identifier = ?, slug = ? WHERE id = ?',
                [$identifier, $slug, $page['id']]);
        } catch (\PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062) throw $error;
            throw $conflict;
        }

        return array_replace($page, ['slug' => $slug, 'identifier' => $identifier]);
    }

    private function assertMarkdownFormat(array $body): void
    {
        if (array_key_exists('format', $body) && $body['format'] !== 'markdown') {
            throw new HttpError(409, 'edit_conflict', 'Recarregue com uma versão do editor que aceite Markdown.');
        }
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

    public function rebuildCache(string $slug): array
    {
        return $this->write($slug, [], null, true, ['NIVEL' => PHP_INT_MAX]);
    }

    public function rebuildCacheIfStale(string $slug, string $cutoff): void
    {
        $this->write($slug, [], null, true, ['NIVEL' => PHP_INT_MAX], staleBefore: $cutoff);
    }

    public function unlinkMissing(mixed $href, array $admin): array
    {
        if (!is_string($href) || PageRelations::missingHref(substr($href, 1)) !== $href) {
            throw new HttpError(422, 'invalid_slug', 'Endereço de página inválido.');
        }
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            if (NormalizedPageRepository::lookup($this->db, substr($href, 1), true) !== null) {
                throw new HttpError(409, 'page_exists', 'A página de destino já existe. Atualize a lista.');
            }
            $rows = $this->db->rows('SELECT p.* FROM pages p WHERE EXISTS (
                SELECT 1 FROM page_missing_links m WHERE m.page_id = p.id AND m.href = ?
            ) ORDER BY p.id FOR UPDATE', [$href]);
            $changed = 0;
            $templateStore = new PageTemplates($this->db);
            foreach ($rows as $page) {
                $original = $page['source'] ?? '';
                $source = $this->renderer->unlinkMissing($original, $href);
                $templates = $templateStore->load((int) $page['id']);
                $updatedTemplates = PageTemplates::unlinkPositionTitles($templates, $href);
                if ($source === $original && $updatedTemplates === $templates) continue;
                $this->write($page['slug'], [
                    'title' => $page['title'], 'source' => $source, 'base_version' => $this->version($page),
                ], null, false, $admin, editedTemplates: PageTemplates::validate($updatedTemplates, stored: true));
                $changed++;
            }
            // An article can inherit references from an inclusion. Refresh those after saving the sources.
            $remaining = $this->db->rows('SELECT DISTINCT p.slug FROM page_missing_links m
                JOIN pages p ON p.id = m.page_id WHERE m.href = ?', [$href]);
            foreach ($remaining as $page) $this->rebuildCache($page['slug']);
            if ($this->db->one('SELECT 1 FROM page_missing_links WHERE href = ? LIMIT 1', [$href])) {
                throw new HttpError(422, 'unsupported_links', 'Há referências em formatos que precisam ser editados manualmente. Nenhuma alteração foi salva.');
            }
            $pdo->commit();
            return ['updated_pages' => $changed];
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    private function write(string $slug, array $body, ?int $restore, bool $rebuild, array $user, ?string $staleBefore = null, ?array $editedTemplates = null): array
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
            } elseif (!$rebuild) {
                $this->assertMarkdownFormat($body);
            }
            $title = $rebuild ? $page['title'] : trim(is_string($body['title'] ?? null) ? $body['title'] : '');
            $source = $rebuild ? ($page['source'] ?? '') : ($body['source'] ?? null);
            if ($title === '' || mb_strlen($title ?? '') > 250) {
                throw new HttpError(422, 'invalid_page', 'Título inválido.');
            }
            $now = date('Y-m-d H:i:s');
            $new = $page === null;
            $renamed = false;
            if ($new || (!$rebuild && $title !== $page['title'])) {
                [$titleSlug, $titleIdentifier] = $this->titleAddress($title);
                [, $identifier] = $new ? $this->newPageAddress($slug) : [$page['slug'], $page['identifier']];
                if ($titleIdentifier !== $identifier) {
                    if ($new) {
                        throw new HttpError(422, 'page_title_mismatch', 'O título informado corresponde a outro endereço.',
                            ['slug' => $titleSlug]);
                    }
                    if ($restore !== null) {
                        // A revision from before a rename can restore content without moving the page back.
                        $title = $page['title'];
                    } else {
                        $page = $this->renamePage($page, $titleSlug, $titleIdentifier);
                        $renamed = true;
                    }
                }
            }
            $page ??= $this->insertPage($slug, $user, $now);
            $last = $this->db->one('SELECT MAX(revision_number) AS revision
                FROM page_revisions WHERE page_id = ?', [$page['id']]);
            $number = (int) $last['revision'];
            $this->db->run('DELETE FROM page_rebuild_queue WHERE page_id = ?', [$page['id']]);
            $relations = new PageRelations($this->db);
            $currentIds = array_map('strval', array_column($relations->categories((int) $page['id']), 'id'));
            $this->validateSource($source);
            if (!$rebuild) $source = $this->normalizeMarkdownLinks($source);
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
            } elseif ($restore !== null) {
                $categoryIds = [];
            }
            $templateStore = new PageTemplates($this->db);
            $currentTemplates = $templateStore->load((int) $page['id']);
            $templates = $editedTemplates ?? $currentTemplates;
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
            if ($restore !== null && $body['redirect_target_id'] !== null) {
                $stored = $this->db->one('SELECT slug FROM pages WHERE id = ?', [$body['redirect_target_id']]);
                if (!$stored) throw new HttpError(422, 'invalid_redirect', 'O destino desta revisão foi excluído.');
                $redirectId = $redirects->validate($stored['slug'], (int) $page['id']);
            } elseif (!$rebuild && array_key_exists('redirect_slug', $body)) {
                $redirectId = $redirects->validate($body['redirect_slug'], (int) $page['id']);
            } elseif ($restore !== null) {
                $redirectId = null;
            }
            $rendered = $this->renderer->render($source, $page['slug'], $templates);
            $rendered['redirect_id'] = $redirectId;
            $edited = !$rebuild && ($new || $title !== $page['title'] || $source !== ($page['source'] ?? '')
                || $categoryIds !== $currentIds || $templates !== $currentTemplates || $redirectId !== $currentRedirectId);
            if ($edited) {
                $templateStore->save((int) $page['id'], $currentTemplates, $templates);
                $number++;
                $this->db->run('INSERT INTO page_revisions
                    (page_id, revision_number, slug, title, source, rendered_html, category_ids, templates, redirect_target_id,
                     is_searchable, access_level_id, created_by, is_expired, created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,?)',
                    [$page['id'], $number, $page['slug'], $title, $source, $rendered['html'], json_encode($categoryIds, JSON_THROW_ON_ERROR), PageTemplates::json($templates), $redirectId,
                     $page['is_searchable'], 1, $user['ID'], $now]);
                $this->db->run('UPDATE pages SET title = ?, source = ?, updated_at = ?, updated_by = ? WHERE id = ?',
                    [$title, $source, $now, $user['ID'], $page['id']]);
                (new Disambiguations($this->db))->syncPage((int) $page['id']);
                $page['title'] = $title;
                $page['source'] = $source;
                $page['updated_at'] = $now;
                $page['updated_by'] = $user['ID'];
            }
            $this->db->run('UPDATE pages SET rendered_html = ?, plain_text = ?, rebuilt_at = ? WHERE id = ?',
                [$rendered['html'], $rendered['text'], $now, $page['id']]);
            if ($new || $renamed) $relations->resolveMissing((int) $page['id'], $page['identifier']);
            $relations->replace((int) $page['id'], $rendered, $categoryIds);
            if ($renamed || $page['rendered_html'] !== $rendered['html']) {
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
