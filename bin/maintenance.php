<?php
declare(strict_types=1);
use MDAWiki\Database;
$config=require dirname(__DIR__).'/config/bootstrap.php';if (PHP_SAPI!=='cli') exit(1);
$storage=$config['storage_dir'];if (!is_dir($storage)) mkdir($storage,0700,true);
$lock=fopen($storage.'/maintenance.lock','c');if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) exit(0);
try {
    $outbox = new MDAWiki\MailOutbox($storage . '/mail-outbox', Closure::fromCallable(new MDAWiki\Mailer($config['mail'], errors: \MDAWiki\SystemErrorLog::fromConfig($config))));
    $delivery = $outbox->dispatch();
    echo 'E-mails: ' . $delivery['sent'] . ' enviados de ' . $delivery['checked'] . " tentativas.\n";
    $db = Database::connectNormalized($config['db']);
    $db->run('DELETE FROM page_visits WHERE visited_at < ? LIMIT 10000', [time() - 31 * 86400]);
    foreach(glob($storage.'/rates/*.json') ?: [] as $file) if (filemtime($file)<time()-86400) unlink($file);
} finally {flock($lock,LOCK_UN);fclose($lock);}
