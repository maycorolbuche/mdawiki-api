<?php
declare(strict_types=1);

namespace MDAWiki;

use DateTimeImmutable;
use DateTimeZone;

final class AdminSubscribers
{
    public function __construct(private Database $db) {}

    public function list(array $query): array
    {
        $after = filter_var($query['after'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($after === false) throw new HttpError(422, 'invalid_cursor', 'Posição inválida.');
        $former = ($query['status'] ?? null) === 'former';
        $active = "(COALESCE(u.is_active, 0) = 1 AND (u.role = 'admin' OR COALESCE(period.active, 0) = 1))";
        $visibility = $former ? "NOT $active AND period.order_id IS NOT NULL" : $active;
        $rows = $this->db->rows("SELECT u.id, u.public_id, u.name, u.display_name, u.email, u.is_active, u.role,
                period.order_id, period.starts_at, period.ends_at, period.revoked_at, period.order_status
            FROM users u LEFT JOIN (
                SELECT ranked.* FROM (
                    SELECT p.*, o.status AS order_status,
                        (p.revoked_at IS NULL AND p.ends_at > UTC_TIMESTAMP() AND o.status = 'approved') AS active,
                        ROW_NUMBER() OVER (PARTITION BY p.user_id
                            ORDER BY (p.revoked_at IS NULL AND p.ends_at > UTC_TIMESTAMP() AND o.status = 'approved') DESC,
                            COALESCE(LEAST(p.ends_at, p.revoked_at), p.ends_at) DESC, p.order_id DESC) AS row_rank
                    FROM plus_periods p JOIN plus_orders o ON o.id = p.order_id AND o.user_id = p.user_id
                    WHERE p.starts_at <= UTC_TIMESTAMP() AND o.approved_at <= UTC_TIMESTAMP()
                      AND (p.revoked_at IS NULL OR p.revoked_at > GREATEST(p.starts_at, o.approved_at))
                ) ranked WHERE ranked.row_rank = 1
            ) period ON period.user_id = u.id
            WHERE u.id > ? AND $visibility ORDER BY u.id LIMIT 51", [$after]);
        $items = [];
        foreach (array_slice($rows, 0, 50) as $row) {
            $lifetime = $row['role'] === 'admin' && (bool) $row['is_active'];
            $items[] = [
                'id' => (int) $row['id'], 'public_id' => $row['public_id'], 'is_active' => (bool) $row['is_active'],
                'name' => $row['display_name'] ?: $row['name'], 'email' => $row['email'], 'lifetime' => $lifetime,
                'order_id' => $row['order_id'] === null ? null : (string) $row['order_id'],
                'starts_at' => $lifetime ? null : self::iso($row['starts_at']),
                'ends_at' => $lifetime ? null : self::iso($row['revoked_at'] === null || $row['revoked_at'] > $row['ends_at'] ? $row['ends_at'] : $row['revoked_at']),
                'editable' => !$lifetime && (bool) $row['is_active'] && $row['revoked_at'] === null && $row['order_status'] === 'approved',
            ];
        }
        return ['items' => $items, 'next' => count($rows) > 50 ? $items[49]['id'] : null];
    }

    public function update(array $input): array
    {
        $user = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $order = $input['order_id'] ?? null;
        if ($user === false || !is_string($order) || !preg_match('/^[1-9][0-9]{0,19}$/D', $order)) {
            throw new HttpError(422, 'invalid_subscription', 'Informe uma vigência válida.');
        }
        $start = self::date($input['starts_at'] ?? null);
        $end = self::date($input['ends_at'] ?? null);
        if ($end <= $start) throw new HttpError(422, 'invalid_subscription_dates', 'O término deve ser posterior ao início.');
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $account = $this->db->one('SELECT role, is_active FROM users WHERE id = ? FOR UPDATE', [$user]);
            $period = $this->db->one("SELECT p.starts_at, p.ends_at, p.revoked_at, o.status
                FROM plus_periods p JOIN plus_orders o ON o.id = p.order_id AND o.user_id = p.user_id
                WHERE p.user_id = ? AND p.order_id = ? FOR UPDATE", [$user, $order]);
            if (!$account || !$account['is_active'] || $account['role'] === 'admin' || !$period
                || $period['revoked_at'] !== null || $period['status'] !== 'approved') {
                throw new HttpError(409, 'subscription_not_editable', 'Esta vigência não está disponível para edição.');
            }
            if (($input['original_starts_at'] ?? null) !== self::iso($period['starts_at'])
                || ($input['original_ends_at'] ?? null) !== self::iso($period['ends_at'])) {
                throw new HttpError(409, 'subscription_changed', 'A vigência mudou. Atualize a lista e tente novamente.');
            }
            $this->db->run('UPDATE plus_periods SET starts_at = ?, ends_at = ? WHERE order_id = ? AND user_id = ?', [$start, $end, $order, $user]);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        return ['updated' => true];
    }

    private static function date(mixed $value): string
    {
        $format = 'Y-m-d\\TH:i:s';
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('America/Sao_Paulo')) : false;
        if (!$date || $date->format($format) !== $value || (int) $date->format('Y') < 1000) {
            throw new HttpError(422, 'invalid_subscription_dates', 'Informe a data e a hora de início e término.');
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function iso(?string $date): ?string
    {
        return $date === null ? null : str_replace(' ', 'T', $date) . 'Z';
    }
}
