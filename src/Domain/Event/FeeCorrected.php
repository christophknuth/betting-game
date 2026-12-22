<?php

declare(strict_types=1);

namespace BettingGame\Domain\Event;

use DateTimeImmutable;

/**
 * B-31: the ticket behind a fee was corrected, and the fee with it.
 *
 * The status and what had been paid are written down although both follow from
 * the events before: whether a payment still covers the fee is a rule, and a
 * rebuild must not decide it anew.
 */
final class FeeCorrected extends DomainEvent
{
    public function __construct(
        private string $feeId,
        private int $participantId,
        private float $amount,
        private float $paidAmount,
        private string $dueDate,
        private string $paymentStatus,
        ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null,
        ?string $causationId = null,
        ?string $correlationId = null
    ) {
        parent::__construct($eventId, $occurredAt, $causationId, $correlationId);
    }

    public function aggregateId(): string
    {
        return $this->feeId;
    }

    public function aggregateType(): string
    {
        return 'fee';
    }

    public function eventType(): string
    {
        return 'fee.corrected';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'fee_id' => $this->feeId,
            'participant_id' => $this->participantId,
            'amount' => $this->amount,
            'paid_amount' => $this->paidAmount,
            'due_date' => $this->dueDate,
            'payment_status' => $this->paymentStatus,
        ];
    }
}
