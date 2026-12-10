<?php
declare(strict_types=1);

namespace MDAWiki;

final class PlusCheckout
{
    private const SOURCE = 'mercado_pago_test';

    public function __construct(private Database $db, private array $config, private ?\Closure $transport = null) {}

    public static function enabled(array $config): bool
    {
        $settings = $config['plus_checkout'] ?? [];
        return ($settings['enabled'] ?? false) && ($config['app_env'] ?? '') !== 'production'
            && preg_match('/^(?:TEST-|APP_USR-).+$/D', $settings['token'] ?? '') === 1
            && ($settings['secret'] ?? '') !== '' && ctype_digit($settings['collector'] ?? '')
            && parse_url($settings['webhook_url'] ?? '', PHP_URL_SCHEME) === 'https'
            && function_exists('curl_init');
    }

    public function dashboard(int $userId): array
    {
        $plans = self::enabled($this->config) ? $this->db->rows(
            "SELECT code, name, duration_months, price_cents, currency FROM plus_plans
             WHERE is_available = 1 AND price_cents > 0 AND currency = 'BRL' ORDER BY duration_months"
        ) : [];
        $orders = $this->db->rows(
            'SELECT o.id, p.name, o.duration_months, o.amount_cents, o.currency, o.status,
                    o.created_at, v.starts_at, v.ends_at, v.revoked_at
             FROM plus_orders o JOIN plus_plans p ON p.id = o.plan_id
             LEFT JOIN plus_periods v ON v.order_id = o.id
             WHERE o.user_id = ? ORDER BY o.id DESC LIMIT 30', [$userId]
        );
        foreach ($orders as &$order) {
            foreach (['created_at', 'starts_at', 'ends_at', 'revoked_at'] as $key) {
                if ($order[$key] !== null) $order[$key] = str_replace(' ', 'T', $order[$key]) . 'Z';
            }
        }
        unset($order);
        return ['plans' => $plans, 'orders' => $orders, 'test_mode' => self::enabled($this->config)];
    }

    public function start(int $userId, mixed $code): array
    {
        $this->requireEnabled();
        if (!is_string($code)) throw new HttpError(422, 'invalid_plan', 'Selecione um plano disponível.');
        $plan = $this->db->one(
            "SELECT * FROM plus_plans WHERE code = ? AND is_available = 1 AND price_cents > 0 AND currency = 'BRL'", [$code]
        );
        if (!$plan) throw new HttpError(422, 'invalid_plan', 'Selecione um plano disponível.');

        $sandboxToken = str_starts_with($this->config['plus_checkout']['token'], 'TEST-');
        if (!$sandboxToken) $this->requireTestSeller();

        $reference = bin2hex(random_bytes(16));
        $this->db->run(
            "INSERT INTO plus_orders (user_id, plan_id, duration_months, amount_cents, currency, status, source, checkout_reference, created_at)
             VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, UTC_TIMESTAMP())",
            [$userId, (int) $plan['id'], (int) $plan['duration_months'], (int) $plan['price_cents'], $plan['currency'], self::SOURCE, $reference]
        );
        $id = $this->db->pdo->lastInsertId();
        $return = rtrim($this->config['frontend_url'], '/') . '/p/plus?pedido=' . $id;
        $preference = $this->request('/checkout/preferences', [
            'items' => [[
                'id' => $plan['code'], 'title' => $plan['name'], 'quantity' => 1,
                'currency_id' => $plan['currency'], 'unit_price' => (int) $plan['price_cents'] / 100,
            ]],
            'external_reference' => $reference,
            'notification_url' => $this->config['plus_checkout']['webhook_url'],
            'back_urls' => ['success' => $return, 'pending' => $return, 'failure' => $return],
        ]);
        $url = $preference[$sandboxToken ? 'sandbox_init_point' : 'init_point'] ?? '';
        $hosts = ['sandbox.mercadopago.com.br', 'sandbox.mercadopago.com'];
        if (!$sandboxToken) array_push($hosts, 'www.mercadopago.com.br', 'www.mercadopago.com');
        if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || !in_array(parse_url($url, PHP_URL_HOST), $hosts, true)) {
            throw new HttpError(502, 'checkout_unavailable', 'Não foi possível abrir o checkout de teste.');
        }
        return ['checkout_url' => $url];
    }

    public function webhook(string $payment, string $requestId, string $signature): void
    {
        $this->requireEnabled();
        if (!preg_match('/^[0-9]{1,24}$/D', $payment) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $requestId)) {
            throw new HttpError(401, 'invalid_signature', 'Notificação inválida.');
        }
        $parts = [];
        foreach (explode(',', $signature) as $pair) {
            [$key, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$key] = $value;
        }
        $ts = $parts['ts'] ?? '';
        $digest = $parts['v1'] ?? '';
        $manifest = "id:$payment;request-id:$requestId;ts:$ts;";
        if (!ctype_digit($ts) || !hash_equals(hash_hmac('sha256', $manifest, $this->config['plus_checkout']['secret']), $digest)) {
            throw new HttpError(401, 'invalid_signature', 'Notificação inválida.');
        }
        $details = $this->request('/v1/payments/' . $payment);
        if ((string) ($details['id'] ?? '') === $payment) $this->applyPayment($details);
    }

    private function applyPayment(array $payment): void
    {
        $reference = $payment['external_reference'] ?? null;
        $status = $payment['status'] ?? '';
        if (!is_string($reference) || !preg_match('/^[a-f0-9]{32}$/D', $reference)
            || (string) ($payment['collector_id'] ?? '') !== $this->config['plus_checkout']['collector']
            || !in_array($status, ['approved', 'refunded', 'charged_back'], true)) return;
        $order = $this->db->one('SELECT id, user_id FROM plus_orders WHERE checkout_reference = ? AND source = ?', [$reference, self::SOURCE]);
        if (!$order) return;

        if (($payment['live_mode'] ?? null) !== false) {
            if (str_starts_with($this->config['plus_checkout']['token'], 'TEST-')) return;
            $this->requireTestSeller();
        }

        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $user = $this->db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [(int) $order['user_id']]);
            $locked = $user ? $this->db->one('SELECT * FROM plus_orders WHERE id = ? FOR UPDATE', [(int) $order['id']]) : null;
            if ($locked) $this->applyLocked($locked, $payment);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    private function applyLocked(array $order, array $payment): void
    {
        $paymentId = (string) $payment['id'];
        $amount = $payment['transaction_amount'] ?? null;
        if ($order['currency'] !== ($payment['currency_id'] ?? null) || !is_numeric($amount)
            || (int) round((float) $amount * 100) !== (int) $order['amount_cents']
            || ($order['payment_reference'] !== null && $order['payment_reference'] !== $paymentId)) return;

        $id = (int) $order['id'];
        if ($payment['status'] !== 'approved') {
            if (!in_array($order['status'], ['pending', 'approved'], true)) return;
            $this->db->run("UPDATE plus_orders SET status = 'refunded', payment_reference = ? WHERE id = ?", [$paymentId, $id]);
            $this->db->run('UPDATE plus_periods SET revoked_at = UTC_TIMESTAMP() WHERE order_id = ? AND revoked_at IS NULL', [$id]);
            return;
        }
        if ($order['status'] !== 'pending' || ($payment['transaction_amount_refunded'] ?? 0) > 0) return;
        $this->db->run("UPDATE plus_orders SET status = 'approved', approved_at = UTC_TIMESTAMP(), payment_reference = ? WHERE id = ?", [$paymentId, $id]);
        $this->db->run(
            "INSERT INTO plus_periods (order_id, user_id, starts_at, ends_at)
             SELECT ?, ?, start_at, DATE_ADD(start_at, INTERVAL ? MONTH)
             FROM (
                 SELECT GREATEST(UTC_TIMESTAMP(), COALESCE(MAX(v.ends_at), UTC_TIMESTAMP())) AS start_at
                 FROM plus_periods v JOIN plus_orders o ON o.id = v.order_id
                 WHERE v.user_id = ? AND v.revoked_at IS NULL AND o.status = 'approved'
             ) AS coverage",
            [$id, (int) $order['user_id'], (int) $order['duration_months'], (int) $order['user_id']]
        );
    }

    private function requireTestSeller(): void
    {
        $seller = $this->request('/users/me');
        if ((string) ($seller['id'] ?? '') !== $this->config['plus_checkout']['collector']
            || !in_array('test_user', (array) ($seller['tags'] ?? []), true)) {
            throw new HttpError(503, 'test_seller_required', 'O checkout precisa de uma conta vendedora de teste.');
        }
    }

    private function requireEnabled(): void
    {
        if (!self::enabled($this->config)) throw new HttpError(503, 'checkout_disabled', 'O checkout de teste está desabilitado.');
    }

    private function request(string $path, ?array $body = null): array
    {
        if ($this->transport) return ($this->transport)($path, $body);
        $curl = curl_init('https://api.mercadopago.com' . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->config['plus_checkout']['token'], 'Content-Type: application/json'],
        ]);
        if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        $result = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $data = is_string($result) ? json_decode($result, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            throw new HttpError(502, 'payment_provider_unavailable', 'Não foi possível consultar o Mercado Pago. Tente novamente.');
        }
        return $data;
    }
}
