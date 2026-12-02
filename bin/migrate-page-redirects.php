<?php
declare(strict_types=1);

use MDAWiki\{Database, HttpError, LegacyPageRepository, MediaStorage, PageRedirects};

if (PHP_SAPI !== 'cli') exit(1);

$config = require dirname(__DIR__) . '/config/bootstrap.php';
try {
    $arguments = array_slice($argv, 1);
    if ($arguments !== [] && $arguments !== ['--apply']) {
        throw new InvalidArgumentException('Uso: php bin/migrate-page-redirects.php [--apply]');
    }
    $apply = $arguments === ['--apply'];
    $pdo = LegacyPageRepository::connect($config['db'], $config['public_max_level'])->connection();
    $pdo->exec('SET NAMES utf8mb4');
    $db = new Database($pdo);
    $redirects = new PageRedirects($db);
    $converted = $skipped = $cursor = 0;
    while ($batch = $db->rows("SELECT id FROM pages WHERE id > ? AND kind = 'article'
            AND LOWER(source) LIKE '%{{{redirecionar:%' ORDER BY id LIMIT 100", [$cursor])) {
        foreach ($batch as $row) {
            $cursor = (int) $row['id'];
            $migrate = function () use ($db, $pdo, $redirects, $cursor, $apply, &$converted, &$skipped): void {
                if ($apply) $pdo->beginTransaction();
                try {
                    $page = $db->one('SELECT slug, source FROM pages WHERE id = ?' . ($apply ? ' FOR UPDATE' : ''), [$cursor]);
                    $source = $page['source'] ?? '';
                    $legacy = PageRedirects::legacyDestination($source);
                    if ($legacy !== null) {
                        $targetId = $redirects->validate($legacy, $cursor);
                        $current = $redirects->destination($cursor);
                        if ($current && (int) $current['id'] !== $targetId) {
                            throw new HttpError(422, 'conflicting_redirect', 'O vínculo atual aponta para outro destino.');
                        }
                        if ($apply) {
                            $db->run('DELETE FROM page_redirects WHERE page_id = ?', [$cursor]);
                            $db->run('INSERT INTO page_redirects (page_id, target_page_id, position) VALUES (?, ?, 1)', [$cursor, $targetId]);
                            $db->run('UPDATE pages SET source = ? WHERE id = ?', [PageRedirects::withoutMarkup($source), $cursor]);
                        }
                        $converted++;
                    }
                    if ($apply) $pdo->commit();
                } catch (Throwable $error) {
                    if ($apply && $pdo->inTransaction()) $pdo->rollBack();
                    if (!$error instanceof HttpError) throw $error;
                    $skipped++;
                    fwrite(STDERR, ($page['slug'] ?? $cursor) . ': ' . $error->getMessage() . "\n");
                }
            };
            if ($apply) MediaStorage::withWriteLock($config['storage_dir'], $migrate);
            else $migrate();
        }
    }
    printf("%s: %d redirecionamento(s), %d pendência(s).\n", $apply ? 'Aplicação' : 'Simulação', $converted, $skipped);
    exit($skipped > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
