<?php
declare(strict_types=1);

namespace MDAWiki;

final class MarkdownMigration
{
    private WikiRenderer $renderer;
    private NormalizedPages $pages;
    private LegacyMarkdownConverter $converter;

    public function __construct(private Database $db, array $config)
    {
        $config['normalized_editor'] = true;
        $config['normalized_read_only'] = true;
        $this->renderer = new WikiRenderer($db, $config);
        $this->pages = new NormalizedPages($db, new Accounts($db, new Session(), $config, static fn () => null), $this->renderer);
        $this->converter = new LegacyMarkdownConverter();
    }

    public function run(?string $slug, bool $apply, bool $rollback, bool $showSource): int
    {
        $after = 0;
        $failures = 0;
        $target = $slug === null ? null : NormalizedPageRepository::lookup($this->db, $slug);
        if ($slug !== null && !$target) throw new \RuntimeException('Página não encontrada: ' . $slug);
        $filter = "kind NOT IN ('image', 'system')";
        if ($target) {
            $filter .= ' AND id = ' . (int) $target['id'];
        } else {
            $filter .= $rollback ? " AND source_format = 'markdown'" : " AND (source_format = 'wiki'
                OR (source_format = 'markdown' AND (source LIKE '%{cor=%' OR source LIKE '%:::cor%'
                    OR source LIKE '%{{Cor:%' OR source LIKE '%{{/Cor}}%'
                    OR source LIKE '%{tamanho=%' OR source LIKE '%TamanhoTexto%')))";
        }
        while ($batch = $this->db->rows("SELECT id, slug, source, source_format FROM pages WHERE id > ? AND $filter ORDER BY id LIMIT 100", [$after])) {
            foreach ($batch as $row) {
                $after = (int) $row['id'];
                $result = ['id'=>$after, 'slug'=>$row['slug']];
                try {
                    $result += $rollback ? $this->rollback($row) : $this->convert($row, $apply, $showSource);
                } catch (\Throwable $error) {
                    $result += ['status'=>'review', 'reason'=>$error->getMessage()];
                }
                if ($result['status'] === 'review') $failures++;
                fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
            }
        }
        return $failures;
    }

    private function convert(array $row, bool $apply, bool $showSource): array
    {
        $pageId = (int) $row['id'];
        if ($row['source_format'] !== 'wiki') {
            $source = $row['source'] ?? '';
            $markdown = LegacyMarkdownConverter::withoutMarkdownTextSize(LegacyMarkdownConverter::withoutMarkdownColors($source));
            $changed = $markdown !== $source;
            $result = ['status'=>$changed ? ($apply ? 'updated_markdown' : 'ready') : 'already_markdown'];
            if ($changed && $showSource) $result['markdown'] = $markdown;
            if ($apply) {
                $result['revisions_converted'] = $this->transaction($row, function () use ($pageId, $row, $source, $markdown, $changed): int {
                    if ($changed) {
                        $this->db->run('UPDATE pages SET source = ? WHERE id = ?', [$markdown, $pageId]);
                        $this->db->run('UPDATE page_markdown_backups SET markdown_hash = ? WHERE page_id = ? AND markdown_hash = ?',
                            [hash('sha256', $markdown), $pageId, hash('sha256', $source)]);
                        $this->pages->rebuildCache($row['slug']);
                    }
                    return MarkdownRevisionMigration::forPage($this->db, $pageId);
                });
            }
            return $result;
        }
        $source = $row['source'] ?? '';
        $markdown = $this->converter->convert($source);
        if (strlen($markdown) > 500000) throw new \RuntimeException('Markdown excede o limite do editor.');
        $templates = (new PageTemplates($this->db))->load((int) $row['id']);
        $after = $this->renderer->renderMarkdown($markdown, $row['slug'], $templates, migration: true);
        // Compare the common body: notes are removed and references become searchable Markdown.
        $body = LegacyMarkdownConverter::withoutEditorialTemplates($source);
        // The legacy renderer drops the last character of a definition term without a colon.
        $legacyBody = preg_replace('~\[codigo\].*?\[/codigo\](*SKIP)(*F)|/\*.*?\*/(*SKIP)(*F)|^;[^:\r\n]+(?=\r?$)~imsu', '$0:', $body);
        $legacyBody = preg_replace_callback('/^={2,6}[^\r\n]*/m',
            static fn (array $heading): string => preg_replace('~\{\{(?:Cor:[^{}\r\n]*|/Cor)\}\}~iu', '', $heading[0]), $legacyBody);
        $before = $this->renderer->render($legacyBody, $row['slug'], templates: $templates);
        if ($body !== $source) {
            $after = $this->renderer->renderMarkdown($this->converter->convert($body), $row['slug'], $templates, migration: true);
        }
        $differences = $this->differences($before, $after);
        $report = $showSource ? ['markdown'=>$markdown] : [];
        if ($differences !== []) return $report + ['status'=>'review', 'differences'=>$differences];
        if (!$apply) return $report + ['status'=>'ready'];

        $converted = $this->transaction($row, function () use ($row, $markdown, $pageId): int {
            $this->db->run('INSERT INTO page_markdown_backups (page_id, wiki_source, markdown_hash) VALUES (?, ?, ?)',
                [$row['id'], $row['source'], hash('sha256', $markdown)]);
            $this->db->run("UPDATE pages SET source = ?, source_format = 'markdown' WHERE id = ?", [$markdown, $row['id']]);
            $this->pages->rebuildCache($row['slug']);
            return MarkdownRevisionMigration::forPage($this->db, $pageId);
        });
        return $report + ['status'=>'converted', 'revisions_converted'=>$converted];
    }

    private function differences(array $before, array $after): array
    {
        $diff = [];
        $sets = [
            'tópicos' => ['headings', static fn (array $row) => [$row['id'], $row['level']]],
            'links internos' => ['links', static fn (array $row) => [PageSlugs::fromTitle($row['slug'], '')[1], Database::id($row['hash'])]],
            'imagens' => ['image_refs', static fn (array $row) => [$row['image_id'] ?? PageSlugs::fromTitle($row['name'], '')[1], $row['template']]],
            'vídeos' => ['videos', static fn (string $url) => $url],
        ];
        foreach ($sets as $label => [$key, $map]) {
            $old = array_map($map, $before[$key]);
            $new = array_map($map, $after[$key]);
            // Renderers can collect references from included pages in different orders.
            if ($key === 'links' || $key === 'image_refs') {
                sort($old);
                sort($new);
            }
            if ($old !== $new) $diff[] = $label;
        }
        // Compare contiguous characters to ignore changes in indentation and paragraph spacing.
        $text = static fn (string $value): string => preg_replace('/\s+/u', '', $value);
        if ($text($before['text']) !== $text($after['text'])) $diff[] = 'texto indexado';
        return $diff;
    }

    private function rollback(array $row): array
    {
        $this->transaction($row, function () use ($row): void {
            $backup = $this->db->one('SELECT wiki_source, markdown_hash FROM page_markdown_backups WHERE page_id = ? FOR UPDATE', [$row['id']]);
            if ($row['source_format'] !== 'markdown' || !$backup) throw new \RuntimeException('Página sem backup de conversão.');
            if (!hash_equals($backup['markdown_hash'], hash('sha256', $row['source'] ?? ''))) {
                throw new \RuntimeException('A fonte mudou após a conversão.');
            }
            $this->db->run("UPDATE pages SET source = ?, source_format = 'wiki' WHERE id = ?", [$backup['wiki_source'], $row['id']]);
            $this->pages->rebuildMigrationCache($row['slug']);
            $this->db->run('DELETE FROM page_markdown_backups WHERE page_id = ?', [$row['id']]);
        });
        return ['status'=>'rolled_back'];
    }

    private function transaction(array $row, callable $update): mixed
    {
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $current = $this->db->one('SELECT source, source_format FROM pages WHERE id = ? FOR UPDATE', [$row['id']]);
            if (!$current || $current['source_format'] !== $row['source_format'] || $current['source'] !== $row['source']) {
                throw new \RuntimeException('A página mudou durante a análise.');
            }
            $result = $update();
            $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }
}
