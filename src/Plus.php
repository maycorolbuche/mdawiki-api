<?php
declare(strict_types=1);

namespace MDAWiki;

use DateTimeImmutable;
use DateTimeZone;

final class Plus
{
    public function __construct(private Database $db) {}

    public function activeUsers(array $userIds): array
    {
        $active = [];
        $now = gmdate('Y-m-d H:i:s');
        foreach (array_chunk(array_values(array_unique(array_filter($userIds))), 500) as $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $rows = $this->db->rows(
                "SELECT u.id
                 FROM users u
                 WHERE u.id IN ($placeholders) AND u.is_active = 1
                   AND (u.role = 'admin' OR EXISTS (
                       SELECT 1 FROM plus_periods periods
                       JOIN plus_orders orders ON orders.user_id = periods.user_id AND orders.id = periods.order_id
                       WHERE periods.user_id = u.id AND periods.revoked_at IS NULL
                         AND periods.starts_at <= ? AND periods.ends_at > ?
                         AND orders.status = 'approved' AND orders.approved_at <= ?
                   ))",
                [...$ids, $now, $now, $now],
            );
            foreach ($rows as $row) $active[(int) $row['id']] = true;
        }
        return $active;
    }

    public function status(int $userId, ?DateTimeImmutable $now = null): array
    {
        $isAdmin = $this->db->one("SELECT id FROM users WHERE id = ? AND role = 'admin' AND is_active = 1", [$userId]);
        if ($isAdmin) {
            return ['active' => true, 'expires_at' => null, 'refresh_after_seconds' => null];
        }

        $utc = new DateTimeZone('UTC');
        $now = ($now ?? new DateTimeImmutable())->setTimezone($utc);
        $timestamp = $now->format('Y-m-d H:i:s');
        $periods = $this->db->rows(
            "SELECT periods.starts_at, periods.ends_at
             FROM plus_periods periods
             JOIN plus_orders orders ON orders.user_id = periods.user_id AND orders.id = periods.order_id
             WHERE periods.user_id = ? AND periods.revoked_at IS NULL AND periods.ends_at > ?
               AND orders.status = 'approved' AND orders.approved_at <= ?
             ORDER BY periods.starts_at, periods.ends_at",
            [$userId, $timestamp, $timestamp],
        );

        $coveredUntil = null;
        $nextStart = null;
        foreach ($periods as $period) {
            if ($period['starts_at'] > ($coveredUntil ?? $timestamp)) {
                $nextStart = $period['starts_at'];
                break;
            }
            $coveredUntil = max($coveredUntil ?? $timestamp, $period['ends_at']);
        }
        $nextChange = $coveredUntil ?? $nextStart;

        return [
            'active' => $coveredUntil !== null,
            'expires_at' => $coveredUntil === null ? null : (new DateTimeImmutable($coveredUntil, $utc))->format(DATE_ATOM),
            'refresh_after_seconds' => $nextChange === null ? null :
                (new DateTimeImmutable($nextChange, $utc))->getTimestamp() - $now->getTimestamp(),
        ];
    }
}
