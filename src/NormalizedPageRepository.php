<?php
declare(strict_types=1);

namespace MDAWiki;

final class NormalizedPageRepository implements PageRepository
{
    private const PUBLIC_PAGE = "p.is_searchable = 1 AND CHAR_LENGTH(p.identifier) > 1 AND p.kind <> 'system'";
    private const COVER_IMAGE = '(SELECT f.storage_key FROM page_images m
            JOIN images i ON i.id = m.image_id JOIN files f ON f.id = i.file_id
            WHERE m.page_id = p.id AND COALESCE(m.is_template, 0) = 0 AND i.access_level_id <= ?
            ORDER BY m.position, m.id LIMIT 1)';
    private const SELECT_PAGE = 'SELECT p.id, p.slug, p.title, p.kind, p.rendered_html AS html,
        p.plain_text AS text, p.rebuilt_at, COALESCE(p.rebuilt_at, p.updated_at) AS updated_at, ' . self::COVER_IMAGE . ' AS image
        FROM pages p';

    public function __construct(private readonly Database $db, private readonly int $maxLevel, private readonly string $mediaUrl, private readonly string $frontendUrl = 'https://mda.wiki.br', private readonly ?\Closure $refresh = null)
    {
    }

    public static function forPublicRequests(Database $db, array $config): self
    {
        return new self($db, (int) $config['public_max_level'], $config['media_public_url'], $config['frontend_url'],
            static fn (string $slug, string $cutoff) => NormalizedPageRebuild::writer($db, $config)->rebuildCacheIfStale($slug, $cutoff));
    }

    public function list(int $limit, string $after): array
    {
        if ($after !== '' && !preg_match('/^[1-9][0-9]{0,19}$/D', $after)) {
            throw new \InvalidArgumentException('Cursor inválido para a base migrada.');
        }
        $rows = $this->db->rows(self::SELECT_PAGE . ' WHERE ' . self::PUBLIC_PAGE
            . ' AND p.id > CAST(? AS UNSIGNED) ORDER BY p.id LIMIT ?', [$this->maxLevel, $after ?: '0', $limit]);

        return array_map($this->withRelations(...), $rows);
    }

    public static function lookup(Database $db, string $slug, bool $lock = false): ?array
    {
        try {
            [, $identifier] = PageSlugs::fromTitle($slug, '');
        } catch (\RuntimeException) {
            return null;
        }
        return $db->one('SELECT * FROM pages WHERE identifier = ?' . ($lock ? ' FOR UPDATE' : ''), [$identifier]);
    }

    public function exportHonors(string $template, ?string $categorySlug): array
    {
        $categoryFilter = '';
        $params = [$template];
        if ($categorySlug !== null) {
            [, $identifier] = PageSlugs::fromTitle($categorySlug, '');
            $categoryFilter = " AND EXISTS (
                SELECT 1 FROM page_categories c JOIN pages category ON category.id = c.category_id
                WHERE c.page_id = p.id AND category.identifier = ? AND category.is_searchable = 1 AND category.kind <> 'system'
            )";
            $params[] = $identifier;
        }
        $rows = $this->db->rows("SELECT p.slug, COALESCE(p.title, p.slug) AS title,
                COALESCE(p.source, '') AS markdown, t.meta
            FROM page_templates t JOIN pages p ON p.id = t.page_id
            WHERE t.template = ? AND " . self::PUBLIC_PAGE . $categoryFilter . " ORDER BY p.title, p.id", $params);
        return array_map(function (array $page) use ($template): array {
            $meta = PageTemplates::validate([[
                'template' => $template,
                'meta' => json_decode($page['meta'], true, flags: JSON_THROW_ON_ERROR),
            ]], stored: true)[0]['meta'];
            return [
                'slug' => $page['slug'],
                'title' => html_entity_decode($page['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'url' => rtrim($this->frontendUrl, '/') . '/' . rawurlencode($page['slug']) . '/',
                'markdown' => $page['markdown'],
                'meta' => $meta,
            ];
        }, $rows);
    }

    public function find(string $slug): ?array
    {
        try {
            [, $identifier] = PageSlugs::fromTitle($slug, '');
        } catch (\RuntimeException) {
            return null;
        }
        $sql = self::SELECT_PAGE . ' WHERE ' . self::PUBLIC_PAGE . ' AND p.identifier = ?';
        $params = [$this->maxLevel, $identifier];
        $row = $this->db->one($sql, $params);
        if ($this->refresh !== null && $row !== null && $row['kind'] !== 'image') {
            $cutoff = date('Y-m-d H:i:s', time() - 3 * 86400);
            if ($row['rebuilt_at'] === null || $row['rebuilt_at'] < $cutoff) {
                ($this->refresh)($row['slug'], $cutoff);
                $row = $this->db->one($sql, $params);
            }
        }
        return $row === null ? null : $this->withRelations($row);
    }

    public function missingPage(string $slug): array
    {
        $page = self::lookup($this->db, $slug);
        $title = ($page['kind'] ?? null) === 'system' ? null : ($page['title'] ?? null);
        if ($title === null || $title === '') {
            $title = str_replace(['-', '_'], ' ', $slug);
        }
        try {
            [, $identifier] = PageSlugs::fromTitle($slug, '');
        } catch (\RuntimeException) {
            return ['title' => $title, 'mentions' => []];
        }
        $mentions = $this->relationCards(
            '(SELECT page_id FROM page_missing_links WHERE href = ?
                UNION SELECT page_id FROM page_links WHERE target_page_id = ?) l JOIN pages p ON p.id = l.page_id',
            'p.id <> ?', ['/' . $identifier, $page['id'] ?? null, $page['id'] ?? 0]);
        return ['title' => $title, 'mentions' => $mentions];
    }

    private function withRelations(array $row): array
    {
        $page = $this->present($row);
        $page = array_replace($page, (new NormalizedArticleHtml($this->db, $this->maxLevel, $this->mediaUrl, $this->frontendUrl))
            ->decorate($page['html'] ?? ''));
        $page['disambiguations'] = (new Disambiguations($this->db))->forPage((int) $page['id']);
        $page['mentions'] = $this->relationCards('page_links l JOIN pages p ON p.id = l.page_id',
            'l.target_page_id = ? AND p.id <> ?', [$page['id'], $page['id']]);
        $page['related_pages'] = $this->relationCards(
            'page_categories own JOIN page_categories related ON related.category_id = own.category_id JOIN pages p ON p.id = related.page_id',
            'own.page_id = ? AND p.id <> ?', [$page['id'], $page['id']], true);
        $categories = $this->db->rows('SELECT p.id, p.slug, p.title FROM page_categories c
            JOIN pages p ON p.id = c.category_id WHERE c.page_id = ? AND ' . self::PUBLIC_PAGE
            . ' ORDER BY c.position, c.id', [$page['id']]);
        $page['categories'] = array_map(static fn (array $category): array => [
            'id' => (string) $category['id'], 'slug' => $category['slug'], 'title' => $category['title'] ?? $category['slug'],
        ], $categories);
        $members = $this->db->rows('SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title
            FROM page_categories c JOIN pages p ON p.id = c.page_id WHERE c.category_id = ? AND ' . self::PUBLIC_PAGE
            . ' ORDER BY p.title, p.id', [$page['id']]);
        $page['category_members'] = array_map(static fn (array $member): array => [
            'id' => (string) $member['id'], 'slug' => $member['slug'], 'title' => $member['title'],
        ], $members);
        $redirect = $this->db->one('SELECT p.slug, COALESCE(p.title, p.slug) AS title FROM page_redirects r JOIN pages p ON p.id = r.target_page_id
            WHERE r.page_id = ? AND ' . self::PUBLIC_PAGE . ' ORDER BY r.position, r.id LIMIT 1',
            [$page['id']]);
        $page['redirect_slug'] = $redirect['slug'] ?? null;
        $page['redirect_title'] = $redirect['title'] ?? null;

        return $page;
    }

    private function relationCards(string $joins, string $where, array $params, bool $randomSample = false): array
    {
        $sql = "SELECT DISTINCT p.id, p.slug, COALESCE(p.title, p.slug) AS title FROM $joins
            WHERE $where AND " . self::PUBLIC_PAGE;
        $sql = $randomSample ? "SELECT * FROM ($sql) AS candidates ORDER BY RAND() LIMIT 5" : $sql . ' ORDER BY title, p.id';
        $rows = $this->db->rows($sql, $params);
        return array_map(static fn (array $row): array => ['id' => (string) $row['id']] + $row, $rows);
    }

    private const CARD = 'p.id, p.slug, COALESCE(p.title, p.slug) AS title,
        COALESCE(p.updated_at, p.created_at) AS updated_at';

    public function search(array $query): array
    {
        $term = $query['q'] ?? '';
        $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
        if (!is_string($term) || mb_strlen($term) > 100 || $limit === false || $offset === false) {
            throw new HttpError(422, 'invalid_search', 'Busca ou paginação inválida.');
        }
        if (trim($term) === '') {
            return ['items' => [], 'next_offset' => null];
        }
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($term)) . '%';
        $cover = str_replace('m.page_id = p.id', 'm.page_id = COALESCE(target.id, p.id)', self::COVER_IMAGE);
        $rows = $this->db->rows('SELECT ' . self::CARD . ",
            LEFT(CASE WHEN target.id IS NULL THEN p.plain_text ELSE target.plain_text END, 240) AS description,
            target.slug AS redirect_slug, COALESCE(target.title, target.slug) AS redirect_title,
            $cover AS image FROM pages p
            LEFT JOIN pages target ON target.id = (
                SELECT r.target_page_id FROM page_redirects r WHERE r.page_id = p.id ORDER BY r.position, r.id LIMIT 1
            ) AND target.is_searchable = 1 AND CHAR_LENGTH(target.identifier) > 1 AND target.kind <> 'system'
            WHERE " . self::PUBLIC_PAGE
            . " AND (p.title LIKE ? ESCAPE '!' OR p.plain_text LIKE ? ESCAPE '!') ORDER BY CASE WHEN p.title LIKE ? ESCAPE '!' THEN 0 ELSE 1 END, p.title, p.id LIMIT ? OFFSET ?",
            [$this->maxLevel, $like, $like, $like, $limit + 1, $offset]);
        return ['items' => array_map($this->card(...), array_slice($rows, 0, $limit)),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null];
    }

    public function catalog(array $query): array
    {
        $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
        if ($limit === false || $offset === false) {
            throw new HttpError(422, 'invalid_pagination', 'Paginação inválida.');
        }

        $type = $query['type'] ?? 'paginas';
        $public = self::PUBLIC_PAGE . " AND p.kind <> 'image' AND p.slug NOT LIKE '@%'";
        $pages = 'SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title FROM pages p WHERE ' . $public;
        $params = [];
        $sql = match ($type) {
            'redirecionamentos' => "SELECT r.id, p.slug, COALESCE(p.title, p.slug) AS title,
                    target.slug AS destination, COALESCE(target.title, target.slug) AS destination_title
                FROM page_redirects r JOIN pages p ON p.id = r.page_id
                JOIN pages target ON target.id = r.target_page_id
                WHERE $public AND target.is_searchable = 1 AND CHAR_LENGTH(target.identifier) > 1
                    AND target.kind NOT IN ('image', 'system') AND target.slug NOT LIKE '@%'",
            'paginas' => $pages,
            'categorias' => $pages . ' AND EXISTS (SELECT 1 FROM page_categories c WHERE c.category_id = p.id)',
            'paginas_sem_categoria' => $pages . ' AND ' . PageRelations::UNCATEGORIZED_ARTICLE,
            'imagens' => 'SELECT i.id, i.slug, COALESCE(i.title, i.slug) AS title, i.meta, f.size_bytes, f.storage_key
                FROM images i LEFT JOIN files f ON f.id = i.file_id WHERE i.access_level_id <= ?',
            'imagens_inexistentes' => 'SELECT i.id, i.slug, COALESCE(i.title, i.slug) AS title
                FROM images i WHERE i.access_level_id <= ? AND i.file_id IS NULL',
            'videos' => "SELECT v.id, p.slug, COALESCE(p.title, p.slug) AS title, v.url
                FROM page_videos v JOIN pages p ON p.id = v.page_id
                WHERE $public AND v.url IS NOT NULL AND v.url <> '' AND v.error_message IS NULL",
            'links_inexistentes' => $this->missingPagesQuery($public),
            default => throw new HttpError(404, 'catalog_not_found', 'Lista não encontrada.'),
        };
        if (in_array($type, ['imagens', 'imagens_inexistentes'], true)) {
            $params[] = $this->maxLevel;
        }
        $rows = $this->db->rows($sql . ' ORDER BY title, id LIMIT ? OFFSET ?', [...$params, $limit + 1, $offset]);
        $items = array_slice($rows, 0, $limit);
        if ($type === 'links_inexistentes') $items = self::withMissingPageSlugs($items);
        if ($type === 'imagens') {
            foreach ($items as &$item) {
                $meta = json_decode($item['meta'], true) ?? [];
                $key = $item['storage_key'];
                $item['image'] = $this->imageUrl($key);
                $item['width'] = $meta['width'] ?? null;
                $item['height'] = $meta['height'] ?? null;
                $item['extension'] = $meta['extension'] ?? ($key ? pathinfo($key, PATHINFO_EXTENSION) : null);
                unset($item['meta'], $item['storage_key']);
            }
            unset($item);
        }
        return ['type' => $type, 'items' => $items,
            'next_offset' => count($rows) > $limit ? $offset + $limit : null];
    }

    private function missingPagesQuery(string $sourceFilter = '', bool $withCount = false): string
    {
        $sourceFilter = $sourceFilter === '' ? '' : $sourceFilter . ' AND ';
        $count = $withCount ? ' COUNT(*) AS reference_count,' : '';
        return "SELECT m.href AS id, SUBSTRING(m.href, 2) AS slug,$count
                    COALESCE(MIN(NULLIF(m.link_text, '')), REPLACE(SUBSTRING(m.href, 2), '-', ' ')) AS title,
                    MIN(CASE WHEN REPLACE(REPLACE(TRIM(m.link_text), ' ', '-'), '_', '-') = SUBSTRING(m.href, 2) COLLATE utf8mb4_unicode_ci
                        THEN m.link_text END) AS slug_title
                FROM page_missing_links m JOIN pages p ON p.id = m.page_id
                WHERE {$sourceFilter}NOT EXISTS (
                    SELECT 1 FROM pages target WHERE target.identifier = SUBSTRING(m.href, 2)
                ) GROUP BY m.href";
    }

    private static function withMissingPageSlugs(array $items): array
    {
        foreach ($items as &$item) {
            if ($item['slug_title'] !== null) {
                try {
                    [$slug, $identifier] = PageSlugs::fromTitle($item['slug_title'], $item['slug']);
                    if ('/' . $identifier === $item['id']) $item['slug'] = $slug;
                } catch (\RuntimeException) {
                    // Keep the stored address when a legacy entry cannot be normalized.
                }
            }
            unset($item['slug_title']);
        }
        unset($item);
        return $items;
    }

    public function adminMissingPages(array $query): array
    {
        $pageSize = 30;
        $page = max(1, (int) (filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1));
        $direction = ($query['order'] ?? null) === 'asc' ? 'ASC' : 'DESC';
        $sort = ($query['sort'] ?? null) === 'title' ? "title $direction" : "reference_count $direction, title";
        $search = is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 250) : '';
        $from = ' FROM (' . $this->missingPagesQuery(withCount: true) . ') missing';
        $params = [];
        if ($search !== '') {
            $pattern = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $from .= " WHERE title LIKE ? ESCAPE '!' OR slug COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!'";
            $params = [$pattern, $pattern];
        }
        $total = (int) $this->db->one('SELECT COUNT(*) AS total' . $from, $params)['total'];
        $page = min($page, max(1, (int) ceil($total / $pageSize)));
        $rows = $this->db->rows('SELECT *' . $from . " ORDER BY $sort, id LIMIT ? OFFSET ?",
            [...$params, $pageSize, ($page - 1) * $pageSize]);
        return ['items' => self::withMissingPageSlugs($rows), 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    public function statistics(): array
    {
        $row = $this->db->one("SELECT COUNT(*) AS pages, (SELECT COUNT(*) FROM images WHERE access_level_id <= ?) AS images,
            SUM(p.view_count) AS views FROM pages p WHERE " . self::PUBLIC_PAGE, [$this->maxLevel]);
        return array_map('intval', $row);
    }

    public function recordVisit(string $slug, Session $session): bool
    {
        $page = self::lookup($this->db, $slug);
        if (!$page || !$this->db->one('SELECT p.id FROM pages p WHERE p.id = ? AND ' . self::PUBLIC_PAGE,
            [$page['id']])) {
            throw new HttpError(404, 'not_found', 'Página não encontrada.');
        }
        $id = (int) $page['id'];
        $now = time();
        $recent = array_filter($session->data['visits'] ?? [], static fn ($time) => $time > $now - 30);
        if (isset($recent[$id])) return false;
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $this->db->run('INSERT INTO page_visits (page_id, visited_at) VALUES (?, ?)', [$id, $now]);
            $this->db->run('UPDATE pages SET view_count = COALESCE(view_count, 0) + 1 WHERE id = ?', [$id]);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        $recent[$id] = $now;
        $session->data['visits'] = $recent;
        return true;
    }

    public function home(): array
    {
        $columns = self::CARD . ', p.plain_text AS description, ' . self::COVER_IMAGE . ' AS image';
        $sql = 'SELECT ' . $columns . ' FROM pages p WHERE ' . self::PUBLIC_PAGE;
        $withContent = " AND p.source REGEXP '[^[:space:]]'";
        $levels = [$this->maxLevel];
        $result = [
            'random' => array_map($this->homeCard(...), $this->db->rows($sql . $withContent . ' AND NOT EXISTS (SELECT 1 FROM page_redirects r WHERE r.page_id = p.id) ORDER BY RAND() LIMIT 3', $levels)),
            'recent' => array_map($this->homeCard(...), $this->db->rows($sql . $withContent . ' ORDER BY updated_at DESC, p.id LIMIT 10', $levels)),
            'popular' => array_map($this->homeCard(...), $this->db->rows($sql . $withContent . ' ORDER BY p.view_count DESC, p.id LIMIT 10', $levels)),
            'missing' => $this->db->rows("SELECT m.href AS id, SUBSTRING(m.href, 2) AS slug,
                    COALESCE(MIN(NULLIF(m.link_text, '')), REPLACE(SUBSTRING(m.href, 2), '-', ' ')) AS title
                FROM page_missing_links m JOIN pages p ON p.id = m.page_id
                WHERE " . self::PUBLIC_PAGE . " AND NOT EXISTS (
                    SELECT 1 FROM pages target WHERE target.identifier = SUBSTRING(m.href, 2)
                ) GROUP BY m.href ORDER BY RAND() LIMIT 10"),
        ];
        $now = time();
        foreach (['top_24h' => 1, 'top_week' => 7, 'top_month' => 30] as $key => $days) {
            $rows = $this->db->rows('SELECT ' . $columns . ', v.views FROM pages p JOIN
                (SELECT page_id, COUNT(*) AS views FROM page_visits
                    WHERE visited_at >= ? AND visited_at <= ? GROUP BY page_id) v ON v.page_id = p.id
                WHERE ' . self::PUBLIC_PAGE . $withContent . ' ORDER BY v.views DESC, p.id LIMIT 10',
                [$this->maxLevel, $now - $days * 86400, $now]);
            $result[$key] = array_map($this->homeCard(...), $rows);
        }
        $result['top_today'] = $result['top_24h']; // Compatibility with older home clients.
        return $result;
    }

    private function homeCard(array $row): array
    {
        $row['description'] = PageSummary::shorten($row['description'], 240);
        return $this->card($row);
    }

    private function card(array $row): array
    {
        $row['id'] = (string) $row['id'];
        $row['description'] ??= '';
        $row['image'] = $this->imageUrl($row['image'] ?? null);
        return $row;
    }

    public function canServeArticleFile(string $key): bool
    {
        return $this->db->one('SELECT f.id FROM files f JOIN images i ON i.access_level_id <= ?
            WHERE f.storage_key = ? AND (i.file_id = f.id OR EXISTS
                (SELECT 1 FROM image_revisions r WHERE r.image_id = i.id AND r.file_id = f.id AND r.access_level_id <= ?)) LIMIT 1',
            [$this->maxLevel, $key, $this->maxLevel]) !== null;
    }

    private function imageUrl(?string $key): ?string
    {
        return $key ? rtrim($this->mediaUrl, '/') . '/' . $key : null;
    }

    private function present(array $row): array
    {
        $row['id'] = (string) $row['id'];
        $row['image'] = $this->imageUrl($row['image'] ?? null);
        return $row;
    }
}
