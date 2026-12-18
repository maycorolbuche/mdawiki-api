<?php
declare(strict_types=1);

namespace MDAWiki;

final class Disambiguations
{
    private const ARTICLES = "p.kind = 'article' AND p.is_searchable = 1 AND CHAR_LENGTH(p.identifier) > 1
        AND CHAR_LENGTH(TRIM(REPLACE(REPLACE(REPLACE(COALESCE(p.source, ''), CHAR(9), ' '), CHAR(10), ' '), CHAR(13), ' '))) > 0";

    public function __construct(private Database $db)
    {
    }

    public function list(): array
    {
        return array_map(static function (array $group): array {
            $group['terms'] = json_decode($group['terms'], true, flags: JSON_THROW_ON_ERROR);
            return $group;
        }, $this->db->rows('SELECT id, name, slug, terms FROM disambiguations ORDER BY name, id'));
    }

    public function show(string $slug): array
    {
        try {
            [, $identifier] = PageSlugs::fromTitle($slug, '');
        } catch (\RuntimeException) {
            $identifier = '';
        }
        $group = $this->db->one('SELECT id, name, slug FROM disambiguations WHERE identifier = ?', [$identifier]);
        $term = self::words($slug);
        if (!$group && $identifier !== '' && $term !== '') {
            foreach ($this->list() as $candidate) {
                if (in_array($term, array_map(self::words(...), $candidate['terms']), true)) {
                    unset($candidate['terms']);
                    $group = $candidate;
                    break;
                }
            }
        }
        if (!$group) throw new HttpError(404, 'not_found', 'Desambiguação não encontrada.');
        $group['pages'] = $this->db->rows('SELECT p.slug, p.title FROM disambiguation_pages d
            JOIN pages p ON p.id = d.page_id WHERE d.disambiguation_id = ? AND ' . self::ARTICLES
            . ' ORDER BY p.title, p.id', [$group['id']]);
        return $group;
    }

    public function forPage(int $pageId): array
    {
        return $this->db->rows('SELECT d.name, d.slug FROM disambiguations d
            JOIN disambiguation_pages dp ON dp.disambiguation_id = d.id
            JOIN pages p ON p.id = dp.page_id WHERE p.id = ? AND ' . self::ARTICLES . ' ORDER BY d.name, d.id', [$pageId]);
    }

    public function save(array $body): array
    {
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        $terms = $body['terms'] ?? null;
        if ($name === '' || mb_strlen($name) > 250 || !is_array($terms) || !array_is_list($terms) || count($terms) > 50) {
            throw new HttpError(422, 'invalid_disambiguation', 'Informe um nome e até 50 termos de busca.');
        }
        try {
            [$slug, $identifier] = PageSlugs::fromTitle($name, '');
        } catch (\RuntimeException) {
            throw new HttpError(422, 'invalid_disambiguation', 'Informe um nome válido.');
        }
        if ($identifier === '' || mb_strlen($slug) > 250 || mb_strlen($identifier) > 250) {
            throw new HttpError(422, 'invalid_disambiguation', 'Informe um nome válido.');
        }
        $unique = [];
        foreach ($terms as $term) {
            if (!is_string($term) || mb_strlen($term) > 100 || self::words($term) === '') {
                throw new HttpError(422, 'invalid_disambiguation', 'Cada termo deve conter de 1 a 100 caracteres e ao menos uma letra ou número.');
            }
            $unique[self::words($term)] ??= trim($term);
        }
        if ($unique === []) throw new HttpError(422, 'invalid_disambiguation', 'Informe pelo menos um termo.');
        $id = $body['id'] ?? null;
        if ($id !== null && ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || !$this->db->one('SELECT id FROM disambiguations WHERE id = ?', [$id]))) {
            throw new HttpError(404, 'not_found', 'Desambiguação não encontrada.');
        }

        $terms = array_values($unique);
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $values = [$name, $slug, $identifier, json_encode($terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
            if ($id === null) {
                $this->db->run('INSERT INTO disambiguations (name, slug, identifier, terms) VALUES (?, ?, ?, ?)', $values);
                $id = $pdo->lastInsertId();
            } else {
                $this->db->run('UPDATE disambiguations SET name = ?, slug = ?, identifier = ?, terms = ? WHERE id = ?', [...$values, $id]);
            }
            $this->db->run('DELETE FROM disambiguation_pages WHERE disambiguation_id = ?', [$id]);
            $normalizedTerms = array_keys($unique);
            foreach ($this->db->rows('SELECT p.id, p.title FROM pages p WHERE ' . self::ARTICLES . ' AND p.title IS NOT NULL') as $page) {
                if (self::matches($page['title'], $normalizedTerms)) {
                    $this->db->run('INSERT INTO disambiguation_pages (disambiguation_id, page_id) VALUES (?, ?)', [$id, $page['id']]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            if ($error instanceof \PDOException && (int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new HttpError(409, 'duplicate_disambiguation', 'Já existe uma desambiguação com esse endereço.');
            }
            throw $error;
        }
        return ['id' => $id, 'name' => $name, 'slug' => $slug, 'terms' => $terms];
    }

    public function remove(array $body): array
    {
        $id = $body['id'] ?? null;
        if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)) {
            throw new HttpError(422, 'invalid_disambiguation', 'Informe uma desambiguação válida.');
        }
        if ($this->db->run('DELETE FROM disambiguations WHERE id = ?', [$id])->rowCount() === 0) {
            throw new HttpError(404, 'not_found', 'Desambiguação não encontrada.');
        }
        return ['deleted' => true];
    }

    public function syncPage(int $id): void
    {
        $this->db->run('DELETE FROM disambiguation_pages WHERE page_id = ?', [$id]);
        $page = $this->db->one('SELECT p.title FROM pages p WHERE p.id = ? AND ' . self::ARTICLES, [$id]);
        if (!isset($page['title'])) return;
        foreach ($this->list() as $group) {
            if (self::matches($page['title'], array_map(self::words(...), $group['terms']))) {
                $this->db->run('INSERT INTO disambiguation_pages (disambiguation_id, page_id) VALUES (?, ?)', [$group['id'], $id]);
            }
        }
    }

    private static function words(string $text): string
    {
        $folded = mb_convert_case($text, MB_CASE_FOLD, 'UTF-8');
        $decomposed = \Normalizer::normalize($folded, \Normalizer::FORM_D);
        if ($decomposed === false) return '';
        $plain = preg_replace('~\p{M}+~u', '', $decomposed);
        return trim(preg_replace('~[^\p{L}\p{N}]+~u', ' ', $plain) ?? '');
    }

    private static function matches(string $title, array $terms): bool
    {
        $title = ' ' . self::words($title) . ' ';
        foreach ($terms as $term) {
            if (str_contains($title, ' ' . $term . ' ')) return true;
        }
        return false;
    }
}
