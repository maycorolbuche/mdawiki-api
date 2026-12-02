<?php
declare(strict_types=1);

use MDAWiki\{Database, LegacyPageRepository, MarkdownRevisionMigration};

if (PHP_SAPI !== 'cli') exit(1);
$config = require dirname(__DIR__) . '/config/bootstrap.php';

try {
    $arguments = array_slice($argv, 1);
    if ($arguments !== [] && $arguments !== ['--apply']) {
        throw new InvalidArgumentException('Uso: php bin/migrate-revisions-markdown.php [--apply]');
    }
    $pdo = LegacyPageRepository::connect($config['db'], $config['public_max_level'])->connection();
    $pdo->exec('SET NAMES utf8mb4');
    $db = new Database($pdo);
    if (!$db->one("SHOW COLUMNS FROM page_revisions LIKE 'source_format'")) {
        fwrite(STDOUT, "A coluna de formato das revisões já foi removida.\n");
        exit(0);
    }
    MarkdownRevisionMigration::run($db, $arguments === ['--apply'], static function (array $row): void {
        fwrite(STDOUT, json_encode($row, JSON_THROW_ON_ERROR) . PHP_EOL);
    });
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
