<?php
declare(strict_types=1);

namespace MDAWiki;

final class PageRedirects
{
    private const MARKUP = '~\{\{\{Redirecionar:([^{}]+)\}\}\}~iu';

    public function __construct(private Database $db)
    {
    }

    public function destination(int $pageId): ?array
    {
        return $this->db->one('SELECT p.id, p.slug FROM page_redirects r JOIN pages p ON p.id = r.target_page_id
            WHERE r.page_id = ? ORDER BY r.position, r.id LIMIT 1', [$pageId]);
    }

    public function validate(mixed $slug, int $originId): ?int
    {
        if ($slug === null) return null;
        if (!is_string($slug) || trim($slug) === '' || mb_strlen($slug) > 250 || preg_match('~[/@?#\x00-\x1f]~u', $slug)) {
            throw new HttpError(422, 'invalid_redirect', 'Informe uma página de destino válida.');
        }
        $page = NormalizedPageRepository::lookup($this->db, $slug);
        $destinationId = isset($page['id']) ? (int) $page['id'] : null;
        $visited = [$originId => true];
        while ($page && (int) $page['is_searchable'] === 1 && $page['kind'] === 'article') {
            $id = (int) $page['id'];
            if (isset($visited[$id])) {
                throw new HttpError(422, 'invalid_redirect', 'O redirecionamento não pode apontar para si mesmo nem formar um ciclo.');
            }
            $visited[$id] = true;
            $next = $this->destination($id);
            if (!$next && trim($page['source'] ?? '') !== '') return $destinationId;
            $page = $next ? NormalizedPageRepository::lookup($this->db, $next['slug']) : null;
        }
        throw new HttpError(422, 'invalid_redirect', 'Escolha uma página pública com conteúdo como destino.');
    }

    public static function legacyDestination(string $source): ?string
    {
        return preg_match(self::MARKUP, $source, $match) ? trim($match[1]) : null;
    }

    public static function withoutMarkup(string $source): string
    {
        return preg_replace(self::MARKUP, '', $source) ?? $source;
    }
}
