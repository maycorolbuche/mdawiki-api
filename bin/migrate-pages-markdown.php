<?php
declare(strict_types=1);

use MDAWiki\{Database, LegacyPageRepository, MarkdownMigration};

if (PHP_SAPI !== 'cli') exit(1);
$config = require dirname(__DIR__) . '/config/bootstrap.php';

try {
    $usage = 'Uso: php bin/migrate-pages-markdown.php [--page=Slug] [--show-source] [--apply | --rollback]';
    $page = null;
    $flags = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--page=') && strlen($arg) > 7 && $page === null) {
            $page = substr($arg, 7);
        } elseif (in_array($arg, ['--apply', '--rollback', '--show-source'], true) && !isset($flags[$arg])) {
            $flags[$arg] = true;
        } else {
            throw new InvalidArgumentException($usage);
        }
    }
    $rollback = isset($flags['--rollback']);
    if ($rollback && ($page === null || isset($flags['--apply']) || isset($flags['--show-source']))) throw new InvalidArgumentException($usage);
    $pdo = LegacyPageRepository::connect($config['db'], $config['public_max_level'])->connection();
    $pdo->exec('SET NAMES utf8mb4');
    $migration = new MarkdownMigration(new Database($pdo), $config);
    exit($migration->run($page, isset($flags['--apply']), $rollback, isset($flags['--show-source'])) > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
