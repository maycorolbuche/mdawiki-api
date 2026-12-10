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
$liveConfig = $config;
$liveConfig['app_env'] = 'production';
$liveConfig['plus_checkout']['mode'] = 'live';
$liveConfig['plus_checkout']['token'] = 'TEST-not-live';
check(!PlusCheckout::enabled($liveConfig), 'Modo real deve rejeitar token TEST.');
$liveConfig['plus_checkout']['token'] = 'APP_USR-live-fixture';
check(PlusCheckout::enabled($liveConfig), 'Configuração explícita deve habilitar checkout real.');
$liveConfig['app_env'] = 'development';
check(PlusCheckout::enabled($liveConfig), 'Dev deve poder testar cobrança real.');
$liveId = 'ORD01KS5AJ6HTK2HRQ3XJ3C2JCKP9';
$remoteLive = ['id' => $liveId, 'checkout_url' => 'https://www.mercadopago.com.br/checkout/fixture', 'user_id' => 42]
    + $payments['ORDTST0000000002'];
$live = new PlusCheckout($db, $liveConfig, static function (string $path, ?array $body) use (&$remoteLive, $liveId): array {
    if ($path === '/v1/orders') {
        $remoteLive['external_reference'] = $body['external_reference'];
        return $remoteLive;
    }
    check($path === '/v1/orders/' . $liveId, 'Consultar somente o pedido real notificado.');
    return $remoteLive;
});
check($live->dashboard(1)['test_mode'] === false, 'Checkout real deve remover aviso de teste.');
$live->start(1, 'plus@example.test', 'plus-3m');
check($db->one('SELECT source FROM plus_orders WHERE payment_reference = ?', [$liveId])['source'] === 'mercado_pago_orders_live',
    'Armazenar origem do pedido real separadamente.');
try {
    $live->webhook('ORDTST0000000002', 'fixture', '');
    throw new RuntimeException('Modo real aceitou ID de teste.');
} catch (HttpError $error) {
    check($error->status === 401, 'ID de teste deve ser rejeitado no modo real.');
}
$timestamp = (string) time();
$digest = hash_hmac('sha256', "id:$liveId;request-id:fixture;ts:$timestamp;", 'fixture-secret');
$liveSignature = "ts=$timestamp,v1=$digest";
$remoteLive['user_id'] = 43;
$live->webhook($liveId, 'fixture', $liveSignature);
check($live->dashboard(1)['orders'][0]['status'] === 'pending', 'Pagamento de outro vendedor deve ser ignorado.');
$remoteLive['user_id'] = 42;
$live->webhook($liveId, 'fixture', $liveSignature);
$live->webhook($liveId, 'fixture', $liveSignature);
check($live->dashboard(1)['orders'][0]['status'] === 'approved'
    && (int) $pdo->query('SELECT COUNT(*) FROM plus_periods')->fetchColumn() === 3,
    'Pagamento real deve conceder apenas um período.');

$db->run("INSERT INTO users (id, email, name, password_hash, public_id, role, is_active)
    VALUES (2, 'admin@example.test', 'Admin Vitalício', 'hash', REPEAT('b', 32), 'admin', 1)");
$db->run("UPDATE plus_periods SET starts_at = '2020-01-01 00:00:00', ends_at = '2020-02-01 00:00:00'
    WHERE user_id = 1");
$subscribers = new MDAWiki\AdminSubscribers($db);
$former = $subscribers->list(['status' => 'former'])['items'];
check(count($former) === 1 && $former[0]['id'] === 1 && $former[0]['editable'], 'Vigências expiradas devem listar o ex-assinante uma vez.');
$admin = $subscribers->list([])['items'];
check(count($admin) === 1 && $admin[0]['lifetime'] && $admin[0]['ends_at'] === null && !$admin[0]['editable'],
    'Administrador tem Plus vitalício sem edição de vigência.');
$input = [
    'user_id' => 1, 'order_id' => $former[0]['order_id'],
    'starts_at' => '2020-01-01T00:00:00', 'ends_at' => '2099-01-01T00:00:00',
    'original_starts_at' => $former[0]['starts_at'], 'original_ends_at' => $former[0]['ends_at'],
];
check($subscribers->update($input)['updated'], 'A edição da vigência deve ser persistida.');
$active = $subscribers->list([])['items'];
check(count($active) === 2 && $active[0]['starts_at'] === '2020-01-01T03:00:00Z'
    && $active[0]['ends_at'] === '2099-01-01T03:00:00Z', 'As datas editadas em Brasília devem ser armazenadas em UTC.');
check((new MDAWiki\Plus($db))->status(1)['active'] && !$subscribers->list(['status' => 'former'])['items'],
    'A vigência renovada deve refletir tanto no benefício quanto na tela.');
try {
    $subscribers->update($input);
    throw new RuntimeException('Vigência antiga sobrescreveu os dados atuais.');
} catch (HttpError $error) {
    check($error->status === 409, 'Edição concorrente deve retornar conflito.');
}
echo "Checkout Plus OK\n";
