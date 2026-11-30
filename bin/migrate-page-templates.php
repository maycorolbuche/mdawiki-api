<?php
declare(strict_types=1);

use MDAWiki\{Database, LegacyPageRepository, NormalizedTemplateMigration};

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$config = require dirname(__DIR__) . '/config/bootstrap.php';
try {
    $arguments = array_slice($argv, 1);
    if ($arguments !== [] && $arguments !== ['--apply']) {
        throw new InvalidArgumentException('Uso: php bin/migrate-page-templates.php [--apply]');
    }
    $pdo = LegacyPageRepository::connect($config['db'], $config['public_max_level'])->connection();
    $pdo->exec('SET NAMES utf8mb4');
    exit(NormalizedTemplateMigration::run(new Database($pdo), $config, $arguments === ['--apply']) > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
