<?php
declare(strict_types=1);

namespace MDAWiki;

use DateTimeImmutable;
use DateTimeZone;

final class Plus
{
    public function __construct(private Database $db) {}

    public function status(int $userId, ?DateTimeImmutable $now = null): array
    {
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
