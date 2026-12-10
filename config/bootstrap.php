<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'MDAWiki\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// Hosting can set environment variables, or use an untracked file outside public/.
$envFile = dirname(__DIR__) . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        if (preg_match('/^[A-Z][A-Z0-9_]*$/', $key) && getenv($key) === false) {
            putenv($key . '=' . trim(trim($value), "\"'"));
        }
    }
}

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'America/Sao_Paulo');
return [
    'ai' => [
        'enabled' => filter_var(getenv('AI_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'admin_user_id' => filter_var(getenv('AI_ADMIN_USER_ID'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
        'api_key' => trim(getenv('OPENAI_API_KEY') ?: ''),
        'model' => trim(getenv('OPENAI_MODEL') ?: 'gpt-5-mini'),
    ],
    'plus_checkout' => [
        'enabled' => filter_var(getenv('PLUS_CHECKOUT_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'mode' => getenv('PLUS_MP_MODE') ?: 'test',
        'token' => getenv(getenv('PLUS_MP_MODE') === 'live' ? 'PLUS_MP_ACCESS_TOKEN' : 'PLUS_MP_TEST_TOKEN') ?: '',
        'secret' => getenv('PLUS_MP_WEBHOOK_SECRET') ?: '',
        'collector' => getenv('PLUS_MP_COLLECTOR_ID') ?: '',
        'webhook_url' => getenv('PLUS_MP_WEBHOOK_URL') ?: '',
    ],
    'app_key' => getenv('APP_KEY') ?: '',
    'storage_dir' => getenv('STORAGE_DIR') ?: dirname(__DIR__).'/var',
    'media_driver' => getenv('MEDIA_STORAGE_DRIVER') ?: 'local',
    'media_r2' => [
        'account_id' => getenv('R2_ACCOUNT_ID') ?: '',
        'bucket' => getenv('R2_BUCKET') ?: '',
        'access_key' => getenv('R2_ACCESS_KEY_ID') ?: '',
        'secret_key' => getenv('R2_SECRET_ACCESS_KEY') ?: '',
    ],
    'media_root' => getenv('MEDIA_ROOT') ?: dirname(__DIR__).'/var/media',
    'media_public_url' => rtrim(getenv('MEDIA_PUBLIC_URL') ?: 'https://api.mda.wiki.br/media','/'),
    'mail' => ['user_copy_to'=>getenv('MAIL_USER_COPY_TO') ?: '', 'admin_to'=>getenv('MAIL_ADMIN_TO') ?: '', 'host'=>getenv('SMTP_HOST') ?: '', 'port'=>(int)(getenv('SMTP_PORT') ?: 587), 'secure'=>getenv('SMTP_SECURE') ?: 'tls', 'username'=>getenv('SMTP_USERNAME') ?: '', 'password'=>getenv('SMTP_PASSWORD') ?: '', 'from'=>getenv('SMTP_FROM') ?: ''],
    'debug' => filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN),
    'app_env' => getenv('APP_ENV') ?: 'production',
    'origins' => array_values(array_filter(array_map('trim', explode(',', getenv('ALLOWED_ORIGINS') ?: '')))),
    'frontend_url' => rtrim(getenv('FRONTEND_URL') ?: 'https://mda.wiki.br', '/'),
    'db' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '3306',
        'database' => getenv('DB_DATABASE') ?: '',
        'username' => getenv('DB_USERNAME') ?: '',
        'password' => getenv('DB_PASSWORD') ?: '',
    ],
    'public_max_level' => (int) (getenv('PUBLIC_MAX_LEVEL') ?: 1),
];

