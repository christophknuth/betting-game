<?php

declare(strict_types=1);

namespace BettingGame\Domain\Model;

use BettingGame\Domain\Event\TicketCorrected;
use BettingGame\Domain\Event\TicketSubmitted;
use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\InvalidArgumentException;
use BettingGame\Domain\ValueObject\DateRange;
use BettingGame\Domain\ValueObject\DrawSchedule;
use BettingGame\Domain\ValueObject\EvenSplit;
use BettingGame\Domain\ValueObject\LottoNumbers;
use BettingGame\Domain\ValueObject\ProcessingFees;
use BettingGame\Domain\ValueObject\Superzahl;
use DateTimeImmutable;

/**
 * The shared ticket submitted once per month.
 *
 * It carries a snapshot of every active bet row. A later correction of a bet
 * row does not reach back into a submitted ticket - that is why the numbers are
 * copied rather than referenced. Where the copy itself is wrong, the ticket is
 * corrected (B-31), and that is a statement about this slip and no other.
 *
 * What was handed in is a start date and a `DrawSchedule`; the period's end and
 * the number of draws are derived from those and then kept as facts of the
 * ticket. Keeping them rather than recomputing them on read is the same
 * reasoning as for the row numbers and the Bearbeitungsentgelt: what a
 * submitted ticket cost must not change because a rule was rewritten later.
 */
final class Ticket
{
    use RecordsEvents;

    public const DRAFT = 'draft';
    public const SUBMITTED = 'submitted';
    public const SETTLED = 'settled';

    /**
     * @param list<array{betRowId: int, participantId: int, numbers: LottoNumbers}> $rows
     */
    private function __construct(
        private int $id,
        private int $tippYearId,
        private DateTimeImmutable $periodStart,
        private DateTimeImmutable $periodEnd,
        private int $drawCount,
        private ?DrawSchedule $schedule,
        private float $totalCost,
        private array $rows,
        private ?Superzahl $superzahl,
        private ?string $lotteryReference,
        private string $status,
        private ?DateTimeImmutable $submittedAt,
        private float $processingFee = 0.0
    ) {
    }

    /**
     * @param list<array{betRowId: int, participantId: int, numbers: LottoNumbers}> $rows
     */
    public static function submit(
        int $id,
        int $tippYearId,
        DateTimeImmutable $periodStart,
        DrawSchedule $schedule,
        DateRange $tippYearRange,
        float $ticketCostPerRow,
        array $rows,
        ?Superzahl $superzahl = null,
        ?string $lotteryReference = null,
        float $processingFee = 0.0
    ): self {
        if ($rows === []) {
            throw new BusinessRuleViolationException('A ticket needs at least one bet row');
        }

        if ($processingFee < 0.0) {
            throw new BusinessRuleViolationException('A processing fee cannot be negative');
        }

        $superzahl = self::printedSuperzahl($superzahl, $lotteryReference);

        // Neither of these is a number anyone hands in: the Laufzeit and the
        // chosen draw days decide them, and the schedule has already refused
        // anything that would leave the ticket without a draw or without a
        // period.
        $periodEnd = $schedule->periodEnd($periodStart);
        $drawCount = $schedule->drawCount();

        self::assertInside($tippYearRange, $periodStart, $periodEnd);
        $totalCost = self::costOf(count($rows), $drawCount, $ticketCostPerRow, $processingFee);

        $ticket = new self(
            $id,
            $tippYearId,
            $periodStart,
            $periodEnd,
            $drawCount,
            $schedule,
            $totalCost,
            array_values($rows),
            $superzahl,
            $lotteryReference,
            self::SUBMITTED,
            new DateTimeImmutable(),
            $processingFee
        );

        $ticket->recordEvent(new TicketSubmitted(
            (string) $id,
            $tippYearId,
            $periodStart->format('Y-m-d'),
            $periodEnd->format('Y-m-d'),
            $schedule->durationWeeks(),
            $schedule->drawDays(),
            $drawCount,
            $totalCost,
            $ticket->rowSnapshots(),
            $superzahl?->value(),
            $lotteryReference,
            $processingFee
        ));

        return $ticket;
    }

    /**
     * B-31: the ticket as it should have been entered.
     *
     * Everything is stated, not only what changed - an absent Superzahl would
     * otherwise mean both "unchanged" and "there is none". The rows are the
     * exception: only the ones named get other numbers. Who is on the ticket
     * does not change, that was settled when it was handed in.
     *
     * A null schedule leaves the period alone. It is what a ticket from before
     * the Laufzeit was recorded has, and no other one.
     *
     * @param array<int, LottoNumbers> $numbers bet row id => what is on the slip
     */
    public function correct(
        DateTimeImmutable $periodStart,
        ?DrawSchedule $schedule,
        DateRange $tippYearRange,
        float $ticketCostPerRow,
        ProcessingFees $processingFees,
        array $numbers,
        ?Superzahl $superzahl,
        ?string $lotteryReference
    ): void {
        $before = $this->state();

        if ($schedule !== null) {
            $this->reschedule($periodStart, $schedule, $tippYearRange, $ticketCostPerRow, $processingFees);
        } elseif ($this->schedule !== null || $periodStart != $this->periodStart) {
            throw new BusinessRuleViolationException('A corrected ticket needs a Laufzeit and its draw days');
        }

        $this->superzahl = self::printedSuperzahl($superzahl, $lotteryReference);
        $this->lotteryReference = $lotteryReference;
        $this->replaceNumbers($numbers);

        if ($this->state() === $before) {
            throw new BusinessRuleViolationException('The corrected ticket is identical to the current one');
        }

        $this->version++;

        $this->recordEvent(new TicketCorrected(
            (string) $this->id,
            $this->periodStart->format('Y-m-d'),
            $this->periodEnd->format('Y-m-d'),
            $this->schedule?->durationWeeks(),
            $this->schedule?->drawDays(),
            $this->drawCount,
            $this->totalCost,
            $this->rowSnapshots(),
            $this->superzahl?->value(),
            $this->lotteryReference,
            $this->processingFee
        ));
    }

    /**
     * The price is only worked out again where the ticket plays longer or
     * shorter than it was billed for. What a Superzahl added later must not do
     * is change what somebody owes.
     */
    private function reschedule(
        DateTimeImmutable $periodStart,
        DrawSchedule $schedule,
        DateRange $tippYearRange,
        float $ticketCostPerRow,
        ProcessingFees $processingFees
    ): void {
        $periodEnd = $schedule->periodEnd($periodStart);
        self::assertInside($tippYearRange, $periodStart, $periodEnd);

        $sameLength = $periodStart->diff($periodEnd)->days === $this->periodStart->diff($this->periodEnd)->days;

        if (!$sameLength || $schedule->drawCount() !== $this->drawCount) {
            $this->drawCount = $schedule->drawCount();
            $this->processingFee = $processingFees->forPeriod($periodStart, $periodEnd);
            $this->totalCost = self::costOf(
                count($this->rows),
                $this->drawCount,
                $ticketCostPerRow,
                $this->processingFee
            );
        }

        $this->periodStart = $periodStart;
        $this->periodEnd = $periodEnd;
        $this->schedule = $schedule;
    }

    /** @param array<int, LottoNumbers> $numbers */
    private function replaceNumbers(array $numbers): void
    {
        $rows = [];

        foreach ($this->rows as $row) {
            $row['numbers'] = $numbers[$row['betRowId']] ?? $row['numbers'];
            unset($numbers[$row['betRowId']]);
            $rows[] = $row;
        }

        if ($numbers !== []) {
            throw new InvalidArgumentException(
                sprintf('Bet row %d is not on this ticket', array_key_first($numbers))
            );
        }

        $this->rows = $rows;
    }

    /**
     * What a correction can change, to tell whether it did.
     *
     * @return list<mixed>
     */
    private function state(): array
    {
        return [
            $this->periodStart->format('Y-m-d'),
            $this->schedule?->durationWeeks(),
            $this->schedule?->drawDays(),
            $this->superzahl?->value(),
            $this->lotteryReference,
            $this->rowSnapshots(),
        ];
    }

    /** @return list<array{bet_row_id: int, participant_id: int, numbers: list<int>}> */
    private function rowSnapshots(): array
    {
        return array_map(
            static fn (array $row): array => [
                'bet_row_id' => $row['betRowId'],
                'participant_id' => $row['participantId'],
                'numbers' => $row['numbers']->toArray(),
            ],
            $this->rows
        );
    }

    /**
     * B-26: the slip has one Superzahl, printed as the last digit of its
     * Losnummer. Typed in differently, every class "+ Superzahl" would be
     * evaluated against a number that is not on the ticket.
     */
    private static function printedSuperzahl(?Superzahl $superzahl, ?string $lotteryReference): ?Superzahl
    {
        $printed = $lotteryReference === null ? null : Superzahl::fromLosnummer($lotteryReference);

        if ($printed !== null && $superzahl !== null && !$printed->equals($superzahl)) {
            throw new BusinessRuleViolationException(sprintf(
                'The Superzahl of ticket number %s is %d, not %d',
                $lotteryReference,
                $printed->value(),
                $superzahl->value()
            ));
        }

        return $superzahl ?? $printed;
    }

    /**
     * Every draw of the ticket has to belong to the year that pays for it.
     *
     * One after the year's last day belongs to the next one, where no ticket
     * covers it: its winnings could not be booked in either, while the draw was
     * billed all the same.
     */
    private static function assertInside(
        DateRange $tippYearRange,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd
    ): void {
        $period = new DateRange($periodStart, $periodEnd);

        if (!$tippYearRange->covers($period)) {
            throw new BusinessRuleViolationException(
                sprintf('The ticket runs %s and is not inside the tipp year %s', $period, $tippYearRange)
            );
        }
    }

    /**
     * The Bearbeitungsentgelt is charged once for the Spielauftrag, not per row
     * and not per draw - which is why it is added rather than folded into the
     * row price, and why the fee shares below no longer divide evenly.
     */
    private static function costOf(
        int $rowCount,
        int $drawCount,
        float $ticketCostPerRow,
        float $processingFee
    ): float {
        return round($rowCount * $drawCount * $ticketCostPerRow + $processingFee, 2);
    }

    /**
     * Rehydrates from the read model without recording events.
     *
     * The schedule is nullable, the period and the draw count are not: a ticket
     * handed in before the Laufzeit was recorded has a period and a number of
     * draws all the same, and those are what it was billed on.
     *
     * @param list<array{betRowId: int, participantId: int, numbers: LottoNumbers}> $rows
     */
    public static function fromProjection(
        int $id,
        int $tippYearId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        int $drawCount,
        ?DrawSchedule $schedule,
        float $totalCost,
        array $rows,
        ?Superzahl $superzahl,
        ?string $lotteryReference,
        string $status,
        ?DateTimeImmutable $submittedAt,
        int $version,
        float $processingFee = 0.0
    ): self {
        $ticket = new self(
            $id,
            $tippYearId,
            $periodStart,
            $periodEnd,
            $drawCount,
            $schedule,
            $totalCost,
            $rows,
            $superzahl,
            $lotteryReference,
            $status,
            $submittedAt,
            $processingFee
        );
        $ticket->markCommitted($version);

        return $ticket;
    }

    /**
     * What each participant owes, in the order of the rows on the ticket.
     *
     * The cost is split evenly across the rows, so everyone pays the same
     * regardless of when they joined the year - but "evenly" has to mean in
     * whole cents. Once the Bearbeitungsentgelt is added, the total is no
     * longer a multiple of the row count: 3 rows x 9 draws x 1.20 plus 1.00 is
     * 33.40, and a third of that is 11.1333... Rounding each share separately
     * would bill 33.39 and quietly lose a cent, every single ticket.
     *
     * `EvenSplit` divides in cents and puts the remainder on the first share -
     * the same convention B-13 states for the payout and B-09 uses per row.
     *
     * @return list<float> one share per row, summing exactly to the total cost
     */
    public function feeShares(): array
    {
        return EvenSplit::of($this->totalCost, count($this->rows));
    }

    /**
     * Whether it takes part in the draw of this day.
     *
     * The same rule `TicketRepository::playsOn()` asks the database for many
     * tickets at once; here it is about this one, as it stands corrected.
     */
    public function plays(DateTimeImmutable $date): bool
    {
        $day = $date->format('Y-m-d');

        return $day >= $this->periodStart->format('Y-m-d')
            && $day <= $this->periodEnd->format('Y-m-d')
            && ($this->schedule === null || $this->schedule->plays($date));
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }

    /**
     * @return list<int>
     */
    public function participantIds(): array
    {
        return array_values(array_unique(
            array_map(static fn (array $row): int => $row['participantId'], $this->rows)
        ));
    }

    public function id(): int
    {
        return $this->id;
    }

    public function tippYearId(): int
    {
        return $this->tippYearId;
    }

    public function periodStart(): DateTimeImmutable
    {
        return $this->periodStart;
    }

    public function periodEnd(): DateTimeImmutable
    {
        return $this->periodEnd;
    }

    public function drawCount(): int
    {
        return $this->drawCount;
    }

    /**
     * What was handed in - the Laufzeit and the draw days.
     *
     * Null for tickets from before those were recorded; their period and draw
     * count still say what they played.
     */
    public function schedule(): ?DrawSchedule
    {
        return $this->schedule;
    }

    /** The Bearbeitungsentgelt charged for this Spielauftrag, as a snapshot. */
    public function processingFee(): float
    {
        return $this->processingFee;
    }

    public function totalCost(): float
    {
        return $this->totalCost;
    }

    /**
     * @return list<array{betRowId: int, participantId: int, numbers: LottoNumbers}>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public function superzahl(): ?Superzahl
    {
        return $this->superzahl;
    }

    public function lotteryReference(): ?string
    {
        return $this->lotteryReference;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function submittedAt(): ?DateTimeImmutable
    {
        return $this->submittedAt;
    }
}
