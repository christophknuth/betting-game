<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\Projection;

use BettingGame\Application\Projection\Projector;
use BettingGame\Domain\Model\Fee;
use BettingGame\Domain\Repository\RecordedEvent;
use BettingGame\Infrastructure\Persistence\Db;
use BettingGame\Support\Row;

final class FeeProjector implements Projector
{
    public const NAME = 'fee_read_model';

    public const EVENT_CHARGED = 'fee.charged';

    public const EVENT_PAYMENT_RECORDED = 'fee.payment_recorded';

    public const EVENT_CORRECTED = 'fee.corrected';

    public function __construct(private Db $db)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function eventTypes(): array
    {
        return [self::EVENT_CHARGED, self::EVENT_PAYMENT_RECORDED, self::EVENT_CORRECTED];
    }

    public function reset(): void
    {
        $this->db->execute('DELETE FROM fee');
    }

    public function apply(RecordedEvent $record): void
    {
        $data = $record->event->toArray();

        match ($record->event->eventType()) {
            self::EVENT_CHARGED => $this->db->execute(
                '
                INSERT INTO fee (
                    fee_id, participant_id, ticket_id, amount, due_date, payment_status, version
                ) VALUES (?, ?, ?, ?, ?, ?, ?)
                ',
                [
                    Row::int($data, 'fee_id'),
                    Row::int($data, 'participant_id'),
                    Row::int($data, 'ticket_id'),
                    Row::float($data, 'amount'),
                    Row::string($data, 'due_date'),
                    Fee::OPEN,
                    $record->version,
                ]
            ),
            self::EVENT_PAYMENT_RECORDED => $this->db->execute(
                '
                UPDATE fee
                SET payment_status = ?, paid_amount = IF(? = ?, amount, paid_amount), paid_at = ?,
                    payment_method = ?, booked_by = ?, note = ?, version = ?
                WHERE fee_id = ?
                ',
                [
                    Row::string($data, 'payment_status'),
                    // Paid means the amount as it stood then: a correction that
                    // follows in the log changes one and not the other.
                    Row::string($data, 'payment_status'),
                    Fee::PAID,
                    Row::nullableString($data, 'paid_at'),
                    Row::nullableString($data, 'payment_method'),
                    Row::nullableString($data, 'booked_by'),
                    Row::nullableString($data, 'note'),
                    $record->version,
                    Row::int($data, 'fee_id'),
                ]
            ),
            self::EVENT_CORRECTED => $this->db->execute(
                '
                UPDATE fee
                SET amount = ?, paid_amount = ?, due_date = ?, payment_status = ?, version = ?
                WHERE fee_id = ?
                ',
                [
                    Row::float($data, 'amount'),
                    Row::float($data, 'paid_amount'),
                    Row::string($data, 'due_date'),
                    Row::string($data, 'payment_status'),
                    $record->version,
                    Row::int($data, 'fee_id'),
                ]
            ),
            default => null,
        };
    }
}
