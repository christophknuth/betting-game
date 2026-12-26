<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\Persistence;

use BettingGame\Domain\Repository\NotificationRepositoryInterface;
use BettingGame\Support\Row;

final class NotificationRepository implements NotificationRepositoryInterface
{
    private const LOCK_PREFIX = 'notification:';

    /**
     * Long enough for a run that has just found nothing more to let go. One that
     * is still sending comes across the new ones by itself.
     */
    private const LOCK_TIMEOUT = 1;

    public function __construct(private Db $db)
    {
    }

    public function add(string $kind, int $reference): void
    {
        // Not INSERT IGNORE, which would swallow an unknown kind as well
        $this->db->execute(
            'INSERT INTO notification (kind, reference) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE reference = VALUES(reference)',
            [$kind, $reference]
        );
    }

    public function nextWaiting(array $except): ?array
    {
        $others = $except === []
            ? ''
            : ' AND notification_id NOT IN (' . implode(', ', array_fill(0, count($except), '?')) . ')';

        $row = $this->db->fetchOne(
            "SELECT notification_id, kind, reference, attempts FROM notification
             WHERE status = ?$others ORDER BY attempts, notification_id LIMIT 1",
            [self::WAITING, ...$except]
        );

        return $row === null ? null : [
            'id' => Row::int($row, 'notification_id'),
            'kind' => Row::string($row, 'kind'),
            'reference' => Row::int($row, 'reference'),
            'attempts' => Row::int($row, 'attempts'),
        ];
    }

    public function recordAttempt(int $id, string $status): void
    {
        $this->db->execute(
            'UPDATE notification SET status = ?, attempts = attempts + 1 WHERE notification_id = ?',
            [$status, $id]
        );
    }

    public function exclusively(callable $work): bool
    {
        // A named lock rather than a mark on the rows: it goes with the
        // connection, so a run that dies leaves nothing behind that would have
        // to be cleared up. The name carries the database, see Migrator.
        $row = $this->db->fetchOne(
            'SELECT GET_LOCK(CONCAT(?, DATABASE()), ?) AS acquired',
            [self::LOCK_PREFIX, self::LOCK_TIMEOUT]
        );

        if ($row === null || Row::nullableInt($row, 'acquired') !== 1) {
            return false;
        }

        try {
            $work();
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(CONCAT(?, DATABASE())) AS released', [self::LOCK_PREFIX]);
        }

        return true;
    }
}
