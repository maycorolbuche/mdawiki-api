<?php
declare(strict_types=1);

use MDAWiki\{Database, HttpError, PlusCheckout};

require dirname(__DIR__) . '/config/bootstrap.php';
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root', 'test');
$db = new Database($pdo);
$pdo->exec('CREATE DATABASE plus_checkout_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo->exec('USE plus_checkout_test');
foreach (['001_database.sql', '017_plus.sql', '019_plus_checkout.sql'] as $file) {
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/migrations/' . $file));
}
$db->run("INSERT INTO users (id, email, name, password_hash, public_id, is_active)
    VALUES (1, 'plus@example.test', 'Comprador Plus', 'hash', REPEAT('a', 32), 1)");
$db->run("UPDATE plus_plans SET price_cents = 1990, is_available = 1 WHERE code = 'plus-3m'");
$config = ['app_env' => 'development', 'frontend_url' => 'https://dev.example.test', 'plus_checkout' => [
    'enabled' => true, 'token' => 'APP_USR-seller-fixture', 'secret' => 'fixture-secret',
    'collector' => '42', 'webhook_url' => 'https://api-dev.example.test/v1/webhooks/mercado-pago',
]];
check(!PlusCheckout::enabled(['app_env' => 'production'] + $config), 'Produção não pode abrir checkout de teste.');
$payments = [];
$references = [];
$transport = function (string $path, ?array $body) use (&$payments, &$references): array {
    if ($path === '/users/me') return ['id' => 42, 'tags' => ['test_user']];
    if ($path === '/checkout/preferences') {
        check($body['items'][0]['unit_price'] === 19.90, 'Valor deve vir do plano.');
        check(str_contains($body['back_urls']['success'], '/p/plus?pedido='), 'Retorno deve apontar ao perfil.');
        $references[] = $body['external_reference'];
        return ['init_point' => 'https://www.mercadopago.com.br/checkout/fixture'];
    }
    return $payments[basename($path)];
};
$checkout = new PlusCheckout($db, $config, $transport);
check(count($checkout->dashboard(1)['plans']) === 1, 'Expor apenas plano disponível e precificado.');
for ($i = 0; $i < 2; $i++) $checkout->start(1, 'plus-3m');
check(!$checkout->dashboard(2)['orders'], 'Usuário não pode ver a compra alheia.');

$notify = static function (string $id) use ($checkout): void {
    $timestamp = (string) time();
    $digest = hash_hmac('sha256', "id:$id;request-id:fixture;ts:$timestamp;", 'fixture-secret');
    $checkout->webhook($id, 'fixture', "ts=$timestamp,v1=$digest");
};
try {
    $checkout->webhook('101', 'fixture', 'ts=123,v1=invalida');
    throw new RuntimeException('Assinatura falsa foi aceita.');
} catch (HttpError $error) {
    check($error->status === 401, 'Assinatura falsa deve retornar 401.');
}
$payments['101'] = [
    'id' => 101, 'external_reference' => $references[0], 'status' => 'pending',
    'live_mode' => true, 'collector_id' => 42, 'transaction_amount' => 19.90, 'currency_id' => 'BRL',
];
$notify('101');
check($checkout->dashboard(1)['orders'][1]['starts_at'] === null, 'Pagamento pendente não concede acesso.');
$payments['101']['status'] = 'approved';
$payments['101']['transaction_amount'] = 10;
$notify('101');
check($checkout->dashboard(1)['orders'][1]['status'] === 'pending', 'Valor divergente não concede acesso.');
$payments['101']['transaction_amount'] = 19.90;
$notify('101');
$notify('101');
$payments['102'] = ['id' => 102, 'external_reference' => $references[1]] + $payments['101'];
$notify('102');
[$renewal, $first] = $checkout->dashboard(1)['orders'];
check($first['status'] === 'approved' && $first['ends_at'] === $renewal['starts_at'], 'Renovação deve continuar a vigência.');
check((int) $pdo->query('SELECT COUNT(*) FROM plus_periods')->fetchColumn() === 2, 'Repetição não pode adicionar vigência.');
$payments['101']['status'] = 'refunded';
$notify('101');
[$unchanged, $refunded] = $checkout->dashboard(1)['orders'];
check($refunded['status'] === 'refunded' && $refunded['revoked_at'] !== null
    && $unchanged['starts_at'] === $renewal['starts_at'], 'Estorno deve revogar apenas seu período.');
echo "Checkout Plus OK\n";
