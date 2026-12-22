<?php

declare(strict_types=1);

namespace BettingGame\Domain\Event;

use DateTimeImmutable;

/**
 * B-29: a booked distribution was put right.
 *
 * It carries the shares as they are now and as they were before. The earlier
 * event has the old ones too, but the question this answers years later is
 * "what did you change and why", and that should not need two events read side
 * by side.
 */
final class PayoutCorrected extends DomainEvent
{
    /**
     * @param list<array<string, mixed>> $shares         participant id and amount
     * @param list<array<string, mixed>> $previousShares the same, as it was
     * @param list<int>                  $drawIds        draws whose winnings were
     *     corrected with it; empty where only the shares were worked out again
     * @param list<int>                  $feeIds         fees taken off the first
     *     time that had been paid
     */
    public function __construct(
        private string $tippYearId,
        private float $totalWinnings,
        private int $participantCount,
        private float $sharePerParticipant,
        private array $shares,
        private float $previousTotalWinnings,
        private array $previousShares,
        private array $drawIds,
        private string $reason,
        private ?string $bookedBy = null,
        private array $feeIds = [],
        ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null,
        ?string $causationId = null,
        ?string $correlationId = null
    ) {
        parent::__construct($eventId, $occurredAt, $causationId, $correlationId);
    }

    public function aggregateId(): string
    {
        return $this->tippYearId;
    }

    public function aggregateType(): string
    {
        return 'tipp_year';
    }

    public function eventType(): string
    {
        return 'tipp_year.payout_corrected';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tipp_year_id' => $this->tippYearId,
            'total_winnings' => $this->totalWinnings,
            'participant_count' => $this->participantCount,
            'share_per_participant' => $this->sharePerParticipant,
            'shares' => $this->shares,
            'previous_total_winnings' => $this->previousTotalWinnings,
            'previous_shares' => $this->previousShares,
            'draw_ids' => $this->drawIds,
            'fee_ids' => $this->feeIds,
            'reason' => $this->reason,
            'booked_by' => $this->bookedBy,
        ];
    }
}
