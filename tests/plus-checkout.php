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
$transport = function (string $path, ?array $body, ?string $key) use (&$payments, &$references): array {
    if ($path === '/users/me') return ['id' => 42, 'tags' => ['test_user']];
    if ($path === '/v1/orders') {
        check($body['items'][0]['unit_price'] === '19.90' && $body['total_amount'] === '19.90', 'Valor deve vir do plano.');
        check($body['payer']['email'] === 'plus@example.test', 'Usar e-mail da sessão.');
        check(preg_match('/^[a-f0-9-]{36}$/D', $key ?? '') === 1, 'Criar order com chave de idempotência.');
        check(str_contains($body['config']['online']['success_url'], '/p/plus?pedido='), 'Retorno deve apontar ao perfil.');
        $references[] = $body['external_reference'];
        return [
            'id' => 'ORDTST000000000' . count($references), 'type' => 'online', 'user_id' => '42',
            'external_reference' => $body['external_reference'], 'currency' => 'BRL',
            'checkout_url' => 'https://www.mercadopago.com.br/checkout/fixture',
        ];
    }
    return $payments[basename($path)];
};
$checkout = new PlusCheckout($db, $config, $transport);
check(count($checkout->dashboard(1)['plans']) === 1, 'Expor apenas plano disponível e precificado.');
for ($i = 0; $i < 2; $i++) $checkout->start(1, 'plus@example.test', 'plus-3m');
check(!$checkout->dashboard(2)['orders'], 'Usuário não pode ver a compra alheia.');

$notify = static function (string $id, bool $lowercase = false) use ($checkout): void {
    $timestamp = (string) time();
    $digest = hash_hmac('sha256', "id:" . ($lowercase ? strtolower($id) : $id) . ";request-id:fixture;ts:$timestamp;", 'fixture-secret');
    $checkout->webhook($id, 'fixture', "ts=$timestamp,v1=$digest");
};
try {
    $checkout->webhook('ORDTST0000000001', 'fixture', 'ts=123,v1=invalida');
    throw new RuntimeException('Assinatura falsa foi aceita.');
} catch (HttpError $error) {
    check($error->status === 401, 'Assinatura falsa deve retornar 401.');
}
$payments['ORDTST0000000001'] = [
    'id' => 'ORDTST0000000001', 'external_reference' => $references[0], 'status' => 'pending',
    'type' => 'online', 'user_id' => 42, 'total_amount' => '19.90', 'total_paid_amount' => '0.00', 'currency' => 'BRL',
];
$notify('ORDTST0000000001');
check($checkout->dashboard(1)['orders'][1]['starts_at'] === null, 'Pagamento pendente não concede acesso.');
$payments['ORDTST0000000001']['status'] = 'processed';
$payments['ORDTST0000000001']['status_detail'] = 'accredited';
$payments['ORDTST0000000001']['total_paid_amount'] = '10.00';
$notify('ORDTST0000000001');
check($checkout->dashboard(1)['orders'][1]['status'] === 'pending', 'Valor divergente não concede acesso.');
$payments['ORDTST0000000001']['total_paid_amount'] = '19.90';
$notify('ORDTST0000000001');
$notify('ORDTST0000000001', true);
$payments['ORDTST0000000002'] = ['id' => 'ORDTST0000000002', 'external_reference' => $references[1]] + $payments['ORDTST0000000001'];
$notify('ORDTST0000000002');
[$renewal, $first] = $checkout->dashboard(1)['orders'];
check($first['status'] === 'approved' && $first['ends_at'] === $renewal['starts_at'], 'Renovação deve continuar a vigência.');
check((int) $pdo->query('SELECT COUNT(*) FROM plus_periods')->fetchColumn() === 2, 'Repetição não pode adicionar vigência.');
$payments['ORDTST0000000001']['status'] = 'refunded';
$payments['ORDTST0000000001']['status_detail'] = 'refunded';
$notify('ORDTST0000000001');
[$unchanged, $refunded] = $checkout->dashboard(1)['orders'];
check($refunded['status'] === 'refunded' && $refunded['revoked_at'] !== null
    && $unchanged['starts_at'] === $renewal['starts_at'], 'Estorno deve revogar apenas seu período.');
echo "Checkout Plus OK\n";
