<?php

declare(strict_types=1);

namespace BettingGame\Domain\Model;

use BettingGame\Domain\Event\MemberAdded;
use BettingGame\Domain\Event\PayoutCorrected;
use BettingGame\Domain\Event\PayoutDistributed;
use BettingGame\Domain\Event\SuccessorAssigned;
use BettingGame\Domain\Event\TippYearCreated;
use BettingGame\Domain\Event\TippYearStatusChanged;
use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\ValueObject\DateRange;
use BettingGame\Domain\ValueObject\DrawSchedule;
use BettingGame\Domain\ValueObject\PayoutShares;
use BettingGame\Domain\ValueObject\ProcessingFees;
use BettingGame\Domain\ValueObject\TippYearStatus;
use DateTimeImmutable;

/**
 * A tipp year: the period a bet row is valid for and winnings are collected in.
 *
 * The period is freely defined and not tied to the calendar. Its lifecycle
 * gates everything else - tickets only during `running`, distribution only
 * once and only from `closed`.
 */
final class TippYear
{
    use RecordsEvents;

    private function __construct(
        private int $id,
        private string $name,
        private DateTimeImmutable $startDate,
        private DateTimeImmutable $endDate,
        private TippYearStatus $status,
        private float $ticketCostPerRow,
        private ProcessingFees $processingFees,
        private DateTimeImmutable $createdAt,
        private ?int $successorId = null
    ) {
    }

    public static function create(
        int $id,
        string $name,
        DateTimeImmutable $startDate,
        DateTimeImmutable $endDate,
        float $ticketCostPerRow,
        ?ProcessingFees $processingFees = null
    ): self {
        if ($endDate <= $startDate) {
            throw new BusinessRuleViolationException('End date must be after start date');
        }

        if ($ticketCostPerRow <= 0.0) {
            throw new BusinessRuleViolationException('Cost per row must be positive');
        }

        $fees = $processingFees ?? ProcessingFees::none();

        $year = new self(
            $id,
            $name,
            $startDate,
            $endDate,
            new TippYearStatus(TippYearStatus::PLANNED),
            $ticketCostPerRow,
            $fees,
            new DateTimeImmutable()
        );

        $year->recordEvent(new TippYearCreated(
            (string) $id,
            $name,
            $startDate->format('Y-m-d'),
            $endDate->format('Y-m-d'),
            $ticketCostPerRow,
            $fees->singleWeek(),
            $fees->multiWeek()
        ));

        return $year;
    }

    /**
     * Rehydrates from the read model without recording events.
     */
    public static function fromProjection(
        int $id,
        string $name,
        DateTimeImmutable $startDate,
        DateTimeImmutable $endDate,
        TippYearStatus $status,
        float $ticketCostPerRow,
        ProcessingFees $processingFees,
        DateTimeImmutable $createdAt,
        int $version,
        ?int $successorId = null
    ): self {
        $year = new self(
            $id,
            $name,
            $startDate,
            $endDate,
            $status,
            $ticketCostPerRow,
            $processingFees,
            $createdAt,
            $successorId
        );
        $year->markCommitted($version);

        return $year;
    }

    /**
     * Tipp years must not overlap, for the same reason bet periods must not:
     * a draw on a given day has to belong to exactly one year, otherwise it
     * would count towards two distributions.
     *
     * @param list<DateRange> $existing
     */
    public static function assertNoOverlap(DateRange $range, array $existing): void
    {
        foreach ($existing as $other) {
            if ($range->overlaps($other)) {
                throw new BusinessRuleViolationException(
                    sprintf('The tipp year %s overlaps the existing tipp year %s', $range, $other)
                );
            }
        }
    }

    public function range(): DateRange
    {
        return new DateRange($this->startDate, $this->endDate);
    }

    /**
     * Moves the year to another status. Every path is allowed.
     *
     * Deliberately not a fixed state machine. Which year runs is an operational
     * decision, and the administrator has to be able to correct one: a year
     * closed a week too early, one started by mistake, one set to `distributed`
     * before anything was. A graph that only goes forwards
     * would not prevent those corrections - it would push them into the
     * database, where they leave no event behind and nobody can see them.
     *
     * The one rule left here is that something has to change. Recording
     * "running -> running" would put an event in the history saying nothing
     * happened.
     *
     * That at most one year runs at a time is *not* decided here: it spans
     * aggregates, and this one cannot see the others. It belongs to
     * ChangeTippYearStatusHandler and, under concurrency, to the unique key on
     * `tipp_year.running_marker`.
     */
    public function changeStatusTo(TippYearStatus $to): void
    {
        if ($this->status->value() === $to->value()) {
            throw new BusinessRuleViolationException(
                sprintf('This tipp year is already %s', $to->value())
            );
        }

        $from = $this->status->value();
        $this->status = $to;
        $this->version++;

        $this->recordEvent(new TippYearStatusChanged((string) $this->id, $from, $to->value()));
    }

    public function start(): void
    {
        $this->changeStatusTo(new TippYearStatus(TippYearStatus::RUNNING));
    }

    public function close(): void
    {
        $this->changeStatusTo(new TippYearStatus(TippYearStatus::CLOSED));
    }

    /**
     * B-19: which year runs next, or null for none.
     *
     * Free to change until the change has been made. Then it is no plan any
     * more but what happened, and it is over with the successor leaving
     * `planned`.
     *
     * That a year follows at most one other is not decided here - it spans
     * aggregates, like "only one runs", and belongs to a unique key as well.
     *
     * @param self|null $current the successor so far
     */
    public function assignSuccessor(?self $successor, ?self $current): void
    {
        if ($successor === null && $current === null) {
            throw new BusinessRuleViolationException('This tipp year has no successor');
        }

        if ($current !== null && !$current->status->isPlanned()) {
            throw new BusinessRuleViolationException(
                sprintf('The change to %s has already happened', $current->name)
            );
        }

        if ($successor !== null) {
            $this->assertCanBeFollowedBy($successor);
        }

        $this->successorId = $successor?->id;
        $this->version++;

        $this->recordEvent(new SuccessorAssigned((string) $this->id, $successor?->id, $current?->id));
    }

    private function assertCanBeFollowedBy(self $successor): void
    {
        if ($successor->id === $this->id) {
            throw new BusinessRuleViolationException('A tipp year cannot follow itself');
        }

        if ($successor->id === $this->successorId) {
            throw new BusinessRuleViolationException(sprintf('%s already is the successor', $successor->name));
        }

        if (!$successor->status->isPlanned()) {
            throw new BusinessRuleViolationException(sprintf(
                'Only a planned tipp year can follow another one, this one is %s',
                $successor->status->value()
            ));
        }

        if ($successor->startDate <= $this->endDate) {
            throw new BusinessRuleViolationException(sprintf(
                'The successor has to begin after %s, it begins on %s',
                $this->endDate->format('Y-m-d'),
                $successor->startDate->format('Y-m-d')
            ));
        }
    }

    /** B-20: its last day is behind us. That day itself still belongs to it. */
    public function isOver(DateTimeImmutable $today): bool
    {
        return $this->endDate < $today->setTime(0, 0);
    }

    /**
     * @param DateTimeImmutable|null $joinedAt when they joined, now if nothing
     *     is said. Before the year starts is normal - that is when most do
     */
    public function addMember(int $participantId, ?DateTimeImmutable $joinedAt = null): void
    {
        if ($this->status->isDistributed()) {
            throw new BusinessRuleViolationException('Cannot add members to a distributed tipp year');
        }

        // Only what somebody states is checked. Adding a member today to a year
        // that is over is a correction, and today is not a claim about it.
        if ($joinedAt !== null && $joinedAt->setTime(0, 0) > $this->endDate) {
            throw new BusinessRuleViolationException(sprintf(
                'Nobody joins on %s, the tipp year ends on %s',
                $joinedAt->format('Y-m-d'),
                $this->endDate->format('Y-m-d')
            ));
        }

        $this->version++;

        $this->recordEvent(new MemberAdded(
            (string) $this->id,
            $participantId,
            ($joinedAt ?? new DateTimeImmutable())->format('c')
        ));
    }

    /**
     * The last Wednesday or Saturday of the year.
     *
     * Null only for a year so short that it covers neither.
     */
    public function lastDrawDay(): ?DateTimeImmutable
    {
        return $this->range()->lastDay(DrawSchedule::isDrawDay(...));
    }

    /**
     * Whether every draw of the year has taken place.
     *
     * On the day itself it counts as over. Whether the figures are in is a
     * separate question, and the evening's draw cannot have been evaluated
     * before it was drawn.
     */
    public function lastDrawIsOver(DateTimeImmutable $today): bool
    {
        $lastDraw = $this->lastDrawDay();

        return $lastDraw === null || $lastDraw <= $today->setTime(0, 0);
    }

    /**
     * What the year itself has to say about being distributed.
     *
     * Asked on its own first, so that a year still running is told that and
     * not that a draw is missing.
     */
    public function assertDistributable(): void
    {
        if ($this->status->isDistributed()) {
            throw new BusinessRuleViolationException('This tipp year has already been distributed');
        }

        if (!$this->status->isClosed()) {
            throw new BusinessRuleViolationException('Only a closed tipp year can be distributed');
        }
    }

    /**
     * Books the annual distribution. Only possible once, and only from `closed`.
     *
     * @param list<array<string, mixed>> $shares
     */
    public function distribute(
        float $totalWinnings,
        int $participantCount,
        float $sharePerParticipant,
        array $shares,
        ?string $bookedBy = null,
        ?string $note = null
    ): void {
        $this->assertDistributable();

        if ($participantCount < 1) {
            throw new BusinessRuleViolationException('A distribution needs at least one participant');
        }

        $this->status = new TippYearStatus(TippYearStatus::DISTRIBUTED);
        $this->version++;

        $this->recordEvent(new PayoutDistributed(
            (string) $this->id,
            $totalWinnings,
            $participantCount,
            $sharePerParticipant,
            $shares,
            $bookedBy,
            $note
        ));
    }

    /**
     * B-29: puts a booked distribution right.
     *
     * The status is left alone. That there is a distribution to correct is
     * asked of the payout itself, by the handler - a year can carry the status
     * without one, and one without the status (B-18).
     *
     * @param list<array<string, mixed>> $previousShares
     * @param list<int>                  $drawIds draws whose winnings were
     *     corrected along with it
     * @param list<int>                  $feeIds fees that had been paid and
     *     were taken off all the same
     */
    public function correctPayout(
        PayoutShares $shares,
        float $previousTotalWinnings,
        array $previousShares,
        array $drawIds,
        string $reason,
        ?string $bookedBy = null,
        array $feeIds = []
    ): void {
        // Money people were told about is changing. The figures say what
        // changed; only this says why.
        if (trim($reason) === '') {
            throw new BusinessRuleViolationException('A correction of the distribution needs a reason');
        }

        $this->version++;

        $this->recordEvent(new PayoutCorrected(
            (string) $this->id,
            $shares->total(),
            $shares->count(),
            $shares->fullShare(),
            $shares->shares(),
            $previousTotalWinnings,
            $previousShares,
            $drawIds,
            trim($reason),
            $bookedBy,
            $feeIds
        ));
    }

    public function acceptsTickets(): bool
    {
        return $this->status->acceptsTickets();
    }

    public function id(): int
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function startDate(): DateTimeImmutable
    {
        return $this->startDate;
    }

    public function endDate(): DateTimeImmutable
    {
        return $this->endDate;
    }

    public function status(): TippYearStatus
    {
        return $this->status;
    }

    public function processingFees(): ProcessingFees
    {
        return $this->processingFees;
    }

    public function ticketCostPerRow(): float
    {
        return $this->ticketCostPerRow;
    }

    public function successorId(): ?int
    {
        return $this->successorId;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
