<?php

declare(strict_types=1);

namespace BettingGame\Domain\Event;

use DateTimeImmutable;

/**
 * B-31: the ticket as it should have been entered.
 *
 * All of it rather than what changed, like the event it follows: whoever reads
 * the history sees two complete tickets next to each other, and a projection
 * needs no memory of the first to apply the second.
 */
final class TicketCorrected extends DomainEvent
{
    /**
     * @param list<array<string, mixed>> $rows bet row id plus the numbers as corrected
     */
    public function __construct(
        private string $ticketId,
        private string $periodStart,
        private string $periodEnd,
        private ?int $durationWeeks,
        private ?string $drawDays,
        private int $drawCount,
        private float $totalCost,
        private array $rows,
        private ?int $superzahl,
        private ?string $lotteryReference,
        private float $processingFee,
        ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null,
        ?string $causationId = null,
        ?string $correlationId = null
    ) {
        parent::__construct($eventId, $occurredAt, $causationId, $correlationId);
    }

    public function aggregateId(): string
    {
        return $this->ticketId;
    }

    public function aggregateType(): string
    {
        return 'ticket';
    }

    public function eventType(): string
    {
        return 'ticket.corrected';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'ticket_id' => $this->ticketId,
            'period_start' => $this->periodStart,
            'period_end' => $this->periodEnd,
            'duration_weeks' => $this->durationWeeks,
            'draw_days' => $this->drawDays,
            'draw_count' => $this->drawCount,
            'total_cost' => $this->totalCost,
            'rows' => $this->rows,
            'superzahl' => $this->superzahl,
            'lottery_reference' => $this->lotteryReference,
            'processing_fee' => $this->processingFee,
        ];
    }
}
