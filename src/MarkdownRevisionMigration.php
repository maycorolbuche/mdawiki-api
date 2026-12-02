<?php
declare(strict_types=1);

namespace MDAWiki;

final class MarkdownRevisionMigration
{
    public static function run(Database $db, bool $apply, callable $report): void
    {
        $after = 0;
        while ($rows = $db->rows("SELECT id, page_id, revision_number, source FROM page_revisions
            WHERE id > ? AND source_format = 'wiki' ORDER BY id LIMIT 100", [$after])) {
            if ($apply) $db->pdo->beginTransaction();
            try {
                foreach ($rows as $row) {
                    $after = $row['id'];
                    $markdown = $row['source'] === null ? null : MarkdownRevisionSource::fromWiki($row['source']);
                    $usesLegacyFence = $markdown !== null && MarkdownRevisionSource::legacySource($markdown) !== null;
                    if ($apply) {
                        $db->run("UPDATE page_revisions SET source = ?, source_format = 'markdown' WHERE id = ?", [$markdown, $after]);
                    }
                    $report(['id' => $row['id'], 'page_id' => $row['page_id'], 'revision' => $row['revision_number'],
                        'status' => $usesLegacyFence ? 'legacy_block' : ($apply ? 'converted' : 'ready')]);
                }
                if ($apply) $db->pdo->commit();
            } catch (\Throwable $error) {
                if ($apply) $db->pdo->rollBack();
                throw $error;
            }
        }
        if ($apply) {
            $pending = $db->one("SELECT id FROM page_revisions WHERE source_format <> 'markdown' LIMIT 1");
            if ($pending) throw new \RuntimeException('Ainda há revisões com formato pendente.');
            $db->pdo->exec('ALTER TABLE page_revisions DROP COLUMN source_format');
        }
    }
}
