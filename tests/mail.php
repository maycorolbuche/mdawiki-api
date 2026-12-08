<?php
declare(strict_types=1);

use MDAWiki\{Accounts, Database, HttpError, MarkdownRenderer, NormalizedPages, Session, WikiMail};

function checkMail(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$config = require dirname(__DIR__) . '/config/bootstrap.php';
$db = Database::connectNormalized($config['db']);
$config = [
    'frontend_url' => 'https://site.mda.wiki.br', 'media_public_url' => 'https://api.mda.wiki.br/media',
    'public_max_level' => 1, 'storage_dir' => sys_get_temp_dir() . '/mdawiki-mail-' . bin2hex(random_bytes(5)),
    'app_key' => str_repeat('test-key-', 8),
    'mail' => ['user_copy_to' => 'copy@example.test; other@example.test, COPY@example.test',
        'admin_to' => 'admin@example.test; staff@example.test'],
];
$config['media_root'] = $config['storage_dir'] . '/media';
$messages = [];
$fail = false;
$send = static function (string $to, string $subject, string $body, array $options) use (&$messages, &$fail): void {
    if ($fail) throw new RuntimeException('SMTP offline');
    $messages[] = compact('to', 'subject', 'body', 'options');
};
$mail = new WikiMail($config, $send);
$accounts = new Accounts($db, new Session(), $config, $send, $mail);

$email = 'mail-new@example.test';
$registration = ['name' => 'Nome <Teste>', 'email' => $email,
    'password' => 'Abc1!2', 'password_confirmation' => 'Abc1!2'];
$accounts->register($registration);
$user = $db->one('SELECT password_hash FROM users WHERE email = ?', [$email]);
checkMail(count($messages) === 3, 'Sends activation, blind copy and admin notice');
[$personal, $copy, $admin] = $messages;
checkMail(preg_match('/code=([0-9]{6})/', $personal['body'], $match) === 1, 'Activation code has six digits');
$code = $match[1];
checkMail($personal['to'] === $email && str_contains($personal['body'], $code), 'User receives their code');
checkMail($copy['to'] === '' && strtolower($copy['options']['bcc']) === 'copy@example.test,other@example.test', 'Copies use hidden recipients with deduplication');
checkMail($copy['options']['original_to'] === $email && !str_contains($copy['body'], $code), 'Preview identifies the original recipient and omits secrets');
checkMail($admin['subject'] === '[user][new] Nome <Teste>' && $admin['to'] === 'admin@example.test,staff@example.test', 'Administrative subject and recipients');
checkMail(str_contains($admin['body'], '&lt;Teste&gt;') && str_contains($admin['body'], $email)
    && !str_contains($admin['body'], $user['password_hash']), 'Administrative profile safely includes user data');
$accounts->activation(['code' => $code, 'email' => $email]);
$accounts->login(['email' => $email, 'password' => 'Abc1!2']);
$accounts->update(['NOME' => 'Nome alterado']);
checkMail(end($messages)['subject'] === '[user][update] Nome alterado', 'Profile changes notify admins');
$pages = new NormalizedPages($db, $accounts, new MarkdownRenderer($db, $config), $mail);
$page = $pages->save('Artigo-de-teste', ['title' => 'Artigo de teste', 'source' => 'Texto original', 'base_version' => '']);
checkMail(end($messages)['subject'] === '[page][new] Artigo de teste' && str_contains(end($messages)['body'], 'Texto original'), 'Page creation includes content');
checkMail(str_contains(end($messages)['body'], 'href="https://site.mda.wiki.br/Artigo-de-teste"'), 'Page notice links to the article');
$edited = $pages->save($page['slug'], ['title' => 'Artigo alterado', 'source' => 'Texto novo', 'base_version' => $page['base_version']]);
checkMail(end($messages)['subject'] === '[page][update] Artigo alterado', 'Page update notifies admins');
checkMail(str_contains(end($messages)['body'], 'href="https://site.mda.wiki.br/Artigo-alterado"'),
    'Page update notice links to the renamed article');
$fail = true;
$saved = $pages->save($edited['slug'], ['title' => 'Artigo salvo', 'source' => 'SMTP offline', 'base_version' => $edited['base_version']]);
checkMail($pages->editor($saved['slug'])['source'] === 'SMTP offline', 'An optional mail failure preserves the update');
$directory = $config['storage_dir'] . '/mail-outbox';
$queued = glob($directory . '/pending-*.json');
checkMail(count($queued) === 1, 'A failed optional notification is queued for retry');
touch($queued[0], time() - 301);
clearstatcache();
$fail = false;
$outbox = new MDAWiki\MailOutbox($directory, $send);
checkMail($outbox->dispatch() === ['checked' => 1, 'sent' => 1], 'An optional notification can be retried by cron');
$fail = true;
try {
    $accounts->register(array_replace($registration, ['email' => 'mail-failed@example.test']));
    throw new RuntimeException('Expected delivery failure');
} catch (HttpError $error) {
    checkMail($error->errorCode === 'mail_delivery_failed', 'Required delivery errors are reported');
}
checkMail(!$db->one('SELECT id FROM users WHERE email = ?', ['mail-failed@example.test']), 'Required delivery failure rolls back registration');
echo "Mail account and event checks passed.\n";
