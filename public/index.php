<?php
declare(strict_types=1);

use MDAWiki\Application;
use MDAWiki\NormalizedPageRepository;
use MDAWiki\{Database,Features,Session,Mailer,Media};

// PHP diagnostics belong in the server log, so the HTTP body stays JSON.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$config = require dirname(__DIR__) . '/config/bootstrap.php';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$database = static function () use ($config): Database {
    static $db = null;
    return $db ??= Database::connectNormalized($config['db']);
};
$repository = static fn () => NormalizedPageRepository::forPublicRequests($database(), $config);
$app = new Application($repository, $config, static function () use ($config, $database) {
    return new Features($database(), new Session(true, $config['storage_dir'] . '/sessions'), $config,
        Closure::fromCallable(new Mailer($config['mail'], errors: \MDAWiki\SystemErrorLog::fromConfig($config))));
});
if (str_starts_with($path, '/media/')) {
    (new Media($config))->serve($path, static fn (string $key): bool => $repository()->canServeArticleFile($key));
}
$method=$_SERVER['REQUEST_METHOD'] ?? 'GET';$body=[];
if (in_array($method,['POST','PUT'],true)) {
    $raw=file_get_contents('php://input',false,null,0,7000001);
    if (strlen($raw)>7000000) { (new MDAWiki\Response(413,['error'=>['code'=>'payload_too_large','message'=>'Arquivo muito grande.']]))->send();exit; }
    try { $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if (!is_array($body)) throw new JsonException(); }
    catch (JsonException $e) { (new MDAWiki\Response(400,['error'=>['code'=>'invalid_json','message'=>'JSON inválido.']]))->send();exit; }
}
if (rtrim($path, '/') === '/v1/webhooks/mercado-pago') {
    try {
        if ($method !== 'POST') throw new MDAWiki\HttpError(405, 'method_not_allowed', 'Método não permitido.');
        if (($body['type'] ?? null) === 'payment') {
            $paymentId = $_GET['data_id'] ?? null;
            if (!is_string($paymentId) || $paymentId !== (string) ($body['data']['id'] ?? '')) {
                throw new MDAWiki\HttpError(401, 'invalid_signature', 'Notificação inválida.');
            }
            (new MDAWiki\PlusCheckout($database(), $config))->webhook(
                $paymentId, $_SERVER['HTTP_X_REQUEST_ID'] ?? '', $_SERVER['HTTP_X_SIGNATURE'] ?? ''
            );
        }
        (new MDAWiki\Response(200, ['received' => true]))->send();
    } catch (MDAWiki\HttpError $error) {
        (new MDAWiki\Response($error->status, ['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]]))->send();
    } catch (Throwable $error) {
        error_log('MDAWiki: falha ao processar notificação Plus (' . get_class($error) . ').');
        (new MDAWiki\Response(503, ['error' => ['code' => 'checkout_unavailable', 'message' => 'Falha temporária.']]))->send();
    }
    exit;
}
$app->handle($method, rtrim($path, '/') ?: '/', $_GET, $_SERVER['HTTP_ORIGIN'] ?? '',$body,$_SERVER['HTTP_X_CSRF_TOKEN'] ?? '',$_SERVER['REMOTE_ADDR'] ?? 'unknown')->send();

