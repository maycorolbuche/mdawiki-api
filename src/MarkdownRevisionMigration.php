<?php
declare(strict_types=1);

namespace MDAWiki;

final class MarkdownRevisionMigration
{
    public static function forPage(Database $db, int $pageId): int
    {
        $revision = $db->one('SELECT * FROM page_revisions WHERE page_id = ? LIMIT 1', [$pageId]);
        if (!isset($revision['source_format'])) return 0;

        $converted = 0;
        self::run($db, true, static function () use (&$converted): void { $converted++; }, $pageId);
        return $converted;
    }

    public static function run(Database $db, bool $apply, callable $report, ?int $pageId = null): void
    {
        $scope = $pageId === null ? '' : ' AND page_id = ?';
        $ownsTransaction = $apply && !$db->pdo->inTransaction();
        $after = 0;
        while ($rows = $db->rows("SELECT id, page_id, revision_number, source FROM page_revisions
            WHERE id > ? AND source_format = 'wiki'$scope ORDER BY id LIMIT 100",
            $pageId === null ? [$after] : [$after, $pageId])) {
            if ($ownsTransaction) $db->pdo->beginTransaction();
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
                if ($ownsTransaction) $db->pdo->commit();
            } catch (\Throwable $error) {
                if ($ownsTransaction) $db->pdo->rollBack();
                throw $error;
            }
        }
        if ($apply && $pageId === null) {
            $pending = $db->one("SELECT id FROM page_revisions WHERE source_format <> 'markdown' LIMIT 1");
            if ($pending) throw new \RuntimeException('Ainda há revisões com formato pendente.');
            $db->pdo->exec('ALTER TABLE page_revisions DROP COLUMN source_format');
        }
    }
}
