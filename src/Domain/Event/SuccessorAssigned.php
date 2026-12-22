<?php

declare(strict_types=1);

namespace BettingGame\Domain\Event;

use DateTimeImmutable;

/** B-19: which tipp year follows, null where none does any more. */
final class SuccessorAssigned extends DomainEvent
{
    public function __construct(
        private string $tippYearId,
        private ?int $successorId,
        private ?int $previousSuccessorId,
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
        return 'tipp_year.successor_assigned';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tipp_year_id' => $this->tippYearId,
            'successor_id' => $this->successorId,
            'previous_successor_id' => $this->previousSuccessorId,
        ];
    }
}
