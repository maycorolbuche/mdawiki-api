<?php
declare(strict_types=1);

namespace MDAWiki;

final class PageRelations
{
    public const UNCATEGORIZED_ARTICLE = "p.kind NOT IN ('image', 'system') AND p.slug NOT LIKE '@%'
        AND p.source REGEXP '[^[:space:]]'
        AND NOT EXISTS (SELECT 1 FROM page_categories c WHERE c.page_id = p.id)
        AND NOT EXISTS (SELECT 1 FROM page_categories c WHERE c.category_id = p.id)
        AND NOT EXISTS (SELECT 1 FROM page_redirects r WHERE r.page_id = p.id)";

    public function __construct(private Database $db)
    {
    }

    public function replace(int $pageId, string $source, array $rendered, ?array $categoryIds = null): void
    {
        foreach (['page_categories', 'page_links', 'page_missing_links', 'page_external_links', 'page_redirects', 'page_includes',
            'page_markup_index', 'page_headings', 'page_images', 'page_videos'] as $table) {
            $this->db->run("DELETE FROM {$table} WHERE page_id = ?", [$pageId]);
        }

        $categoryIds ??= $this->categoryIds(array_column($rendered['categories'], 'title'));
        foreach ($categoryIds as $position => $id) {
            $this->db->run('INSERT INTO page_categories (page_id, category_id, position) VALUES (?, ?, ?)',
                [$pageId, $id, $position + 1]);
        }
        foreach ($rendered['links'] as $i => $link) {
            $id = $this->target($link['slug']);
            if ($id !== null) {
                $this->db->run('INSERT INTO page_links (page_id, target_page_id, position, fragment, link_text)
                    VALUES (?, ?, ?, ?, ?)', [$pageId, $id, $i + 1, self::field($link['hash']), self::field($link['title'])]);
            } elseif (($href = self::missingHref($link['slug'])) !== null) {
                $this->db->run('INSERT INTO page_missing_links (page_id, href, position, fragment, link_text)
                    VALUES (?, ?, ?, ?, ?)', [$pageId, $href, $i + 1, self::field($link['hash']), self::field($link['title'])]);
            }
        }
        foreach ($rendered['external_links'] as $i => $link) {
            $this->db->run('INSERT INTO page_external_links (page_id, position, href, link_text) VALUES (?, ?, ?, ?)',
                [$pageId, $i + 1, self::field($link['url']), self::field($link['title'])]);
        }
        $redirectId = array_key_exists('redirect_id', $rendered) ? $rendered['redirect_id']
            : ($rendered['redirect'] === null ? null : $this->target($rendered['redirect']));
        if ($redirectId !== null && $redirectId !== $pageId) {
            $this->db->run('INSERT INTO page_redirects (page_id, target_page_id, position) VALUES (?, ?, 1)', [$pageId, $redirectId]);
        }

        $includes = $rendered['includes'];
        if (!isset($rendered['markdown'])) {
            preg_match_all('~{{Incluir:([^{}]+)}}~iu', $source, $matches);
            $includes = array_map(static fn (string $include): array =>
                array_pad(explode('#', trim($include), 2), 2, ''), $matches[1]);
        }
        foreach ($includes as $i => [$name, $section]) {
            $id = $this->target(trim($name));
            if ($id !== null && $id !== $pageId) {
                $this->db->run('INSERT INTO page_includes (page_id, target_page_id, position, section_anchor) VALUES (?, ?, ?, ?)',
                    [$pageId, $id, $i + 1, self::field($section)]);
            }
        }
        foreach ($rendered['templates'] as $i => $template) {
            $this->db->run('INSERT INTO page_markup_index (page_id, position, template_key, template_source) VALUES (?, ?, ?, ?)',
                [$pageId, $i + 1, self::field(Database::id($template)), self::field('{{' . $template . '}}')]);
        }
        foreach ($rendered['headings'] as $i => $heading) {
            $this->db->run('INSERT INTO page_headings (page_id, position, title, heading_key, anchor, heading_level)
                VALUES (?, ?, ?, ?, ?, ?)', [$pageId, $i + 1, self::field($heading['title']),
                    self::field($heading['id']), self::field($heading['id']), $heading['level']]);
        }
        foreach ($rendered['videos'] as $i => $video) {
            $this->db->run('INSERT INTO page_videos (page_id, position, url) VALUES (?, ?, ?)', [$pageId, $i + 1, self::field($video)]);
        }
        $this->replaceMedia($pageId, $rendered);
    }

    public function resolveMissing(int $targetId, string $identifier): void
    {
        $href = '/' . $identifier;
        $this->db->run('INSERT INTO page_links (page_id, target_page_id, position, fragment, link_text)
            SELECT page_id, ?, position, fragment, link_text FROM page_missing_links WHERE href = ?', [$targetId, $href]);
        $this->db->run('DELETE FROM page_missing_links WHERE href = ?', [$href]);
    }

    private static function missingHref(string $slug): ?string
    {
        if (str_contains($slug, '\\') || preg_match('~[/\x00-\x1f\x7f?#]|^(?:page@|imagem@)~iu', $slug)) return null;
        try {
            [, $identifier] = PageSlugs::fromTitle($slug, '');
        } catch (\RuntimeException) {
            return null;
        }
        return mb_strlen($identifier) >= 2 && mb_strlen($identifier) <= 250 ? '/' . $identifier : null;
    }

    private function replaceMedia(int $pageId, array $rendered): void
    {
        $refs = $rendered['image_refs'] ?? [];
        $urls = array_fill_keys(array_map(static fn (array $ref) => (string) parse_url($ref['url'], PHP_URL_PATH), $refs), true);
        $position = 0;
        $images = new NormalizedImages($this->db, []);
        foreach ($refs as $ref) {
            $id = $ref['image_id'] ?? $images->ensureReference($ref['name'] ?? '');
            if ($id !== null) {
                $this->db->run('INSERT INTO page_images (page_id, image_id, position, is_template) VALUES (?, ?, ?, ?)',
                    [$pageId, $id, ++$position, (int) ($ref['template'] === 'S')]);
            }
        }
        foreach ($rendered['images'] as $url) {
            $path = parse_url($url, PHP_URL_PATH);
            if (isset($urls[$path]) || !is_string($path) || !preg_match('~(?:^|/)(articles/[a-f0-9]{64}\\.[a-z0-9]+)$~D', $path, $match)) {
                continue;
            }
            foreach ($this->db->rows('SELECT i.id FROM images i JOIN files f ON f.id = i.file_id
                WHERE f.storage_key = ? ORDER BY i.id', [$match[1]]) as $row) {
                $this->db->run('INSERT INTO page_images (page_id, image_id, position, is_template) VALUES (?, ?, ?, 0)',
                    [$pageId, $row['id'], ++$position]);
            }
        }
    }

    public function categories(int $pageId): array
    {
        return $this->db->rows('SELECT p.id, p.slug, COALESCE(p.title, p.slug) AS title
            FROM page_categories c JOIN pages p ON p.id = c.category_id
            WHERE c.page_id = ? ORDER BY c.position, c.id', [$pageId]);
    }

    public function categoryIds(array $names): array
    {
        $ids = [];
        foreach ($names as $name) {
            $id = $this->category($name);
            $ids[$id] = (string) $id;
        }
        return array_values($ids);
    }

    private function category(string $title): int
    {
        $existing = NormalizedPageRepository::lookup($this->db, $title);
        if ($existing !== null) {
            if ($existing['kind'] === 'image' || $existing['kind'] === 'system') {
                throw new HttpError(422, 'invalid_category', 'Informe uma página válida para a categoria.');
            }
            return (int) $existing['id'];
        }
        try {
            [$slug, $identifier] = PageSlugs::fromTitle($title, '');
        } catch (\RuntimeException) {
            throw new HttpError(422, 'invalid_category', 'Informe um nome de categoria válido.');
        }
        if (mb_strlen($identifier) < 2 || mb_strlen($title) > 250 || mb_strlen($identifier) > 250
            || str_starts_with(mb_strtolower($title), 'page@')) {
            throw new HttpError(422, 'invalid_category', 'Informe um nome de categoria válido.');
        }
        $now = date('Y-m-d H:i:s');
        $this->db->run("INSERT INTO pages
            (identifier, slug, title, kind, source, rendered_html, plain_text,
             is_searchable, view_count, created_at, updated_at, rebuilt_at)
            VALUES (?, ?, ?, 'article', '', '', '', 1, 0, ?, ?, ?)
            ON DUPLICATE KEY UPDATE id = id",
            [$identifier, $slug, $title, $now, $now, $now]);
        $page = $this->db->one('SELECT id FROM pages WHERE identifier = ? FOR UPDATE', [$identifier]);
        $id = (int) $page['id'];
        $this->resolveMissing($id, $identifier);
        return $id;
    }

    private function target(string $slug): ?int
    {
        $page = NormalizedPageRepository::lookup($this->db, $slug);
        return $page === null ? null : (int) $page['id'];
    }

    private static function field(string $value): string
    {
        return mb_substr($value, 0, 250);
    }
}
