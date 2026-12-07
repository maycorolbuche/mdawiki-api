<?php
declare(strict_types=1);

use MDAWiki\{Database, NormalizedPageRebuild};

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$config = require dirname(__DIR__) . '/config/bootstrap.php';
try {
    if (count($argv) !== 1) {
        throw new InvalidArgumentException('Uso: php bin/rebuild-normalized-pages.php');
    }
    exit(NormalizedPageRebuild::run(Database::connectNormalized($config['db']), $config) > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
