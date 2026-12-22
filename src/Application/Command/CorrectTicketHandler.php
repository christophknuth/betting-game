<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Model\Draw;
use BettingGame\Domain\Model\Ticket;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\FeeRepositoryInterface;
use BettingGame\Domain\Repository\TicketRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Domain\Service\WinningsDistribution;
use BettingGame\Domain\ValueObject\DrawSchedule;
use BettingGame\Domain\ValueObject\LottoNumbers;
use BettingGame\Domain\ValueObject\Superzahl;
use DateTimeImmutable;

/**
 * B-31: puts a ticket right that was entered wrongly, and everything that was
 * worked out from it.
 *
 * Two things hang off a ticket. **The fees**: a Laufzeit that was wrong was
 * billed wrongly. **The draws**: which ones it played in, and what its rows hit
 * in them.
 *
 * Winnings already booked stay as they are. They were read off a statement, and
 * a correction made here does not know a better figure - but it can move a row
 * into another class, so the draws where that happened are named in the answer
 * for somebody to look at again (B-09).
 *
 * Not once the year has been distributed: the shares were cut from all of this.
 */
final class CorrectTicketHandler
{
    public function __construct(
        private TicketRepositoryInterface $tickets,
        private TippYearRepositoryInterface $tippYears,
        private DrawRepositoryInterface $draws,
        private FeeRepositoryInterface $fees,
        private EvaluateDrawRows $evaluateRows,
        private Transaction $transaction
    ) {
    }

    public function handle(CorrectTicketCommand $command): CommandResult
    {
        $ticket = $this->tickets->find($command->ticketId);

        if ($ticket === null) {
            throw new EntityNotFoundException("Ticket {$command->ticketId} does not exist");
        }

        $tippYear = $this->tippYears->find($ticket->tippYearId());

        if ($tippYear === null) {
            throw new EntityNotFoundException("Tipp year {$ticket->tippYearId()} does not exist");
        }

        // Asked of the distribution and not of the status, see B-09
        if ($this->tippYears->findPayout($tippYear->id()) !== null) {
            throw new BusinessRuleViolationException(
                'This tipp year has been distributed, its tickets cannot be corrected any more'
            );
        }

        $coveredBefore = $this->coveringTickets($ticket->tippYearId());

        $ticket->correct(
            new DateTimeImmutable($command->periodStart),
            $command->durationWeeks === null || $command->drawDays === null
                ? null
                : new DrawSchedule($command->durationWeeks, $command->drawDays),
            $tippYear->range(),
            $tippYear->ticketCostPerRow(),
            $tippYear->processingFees(),
            array_map(static fn (array $numbers): LottoNumbers => new LottoNumbers($numbers), $command->rows),
            $command->superzahl === null ? null : new Superzahl($command->superzahl),
            $command->lotteryReference
        );

        // All of it or none: a ticket whose fees or hits still belong to the
        // version before is the state this is meant to end.
        [$changedFees, $drawsToCheck] = $this->transaction->run(
            function () use ($ticket, $coveredBefore): array {
                // uk_year_period rejects a move onto a day another one starts on
                $this->tickets->save($ticket);

                return [$this->correctFees($ticket), $this->evaluateAgain($ticket, $coveredBefore)];
            }
        );

        return CommandResult::accepted(
            $ticket->id(),
            sprintf(
                'Ticket corrected, %d draws until %s, %.2f total',
                $ticket->drawCount(),
                $ticket->periodEnd()->format('Y-m-d'),
                $ticket->totalCost()
            ),
            ['changedFees' => $changedFees, 'drawsToCheck' => $drawsToCheck]
        );
    }

    /**
     * Position by position, the way SubmitTicketHandler charged them, so the
     * odd cent stays with whoever had it.
     *
     * @return int how many of them come to another amount
     */
    private function correctFees(Ticket $ticket): int
    {
        $shares = $ticket->feeShares();
        $changed = 0;

        foreach ($ticket->participantIds() as $index => $participantId) {
            $fee = $this->fees->findByParticipantAndTicket($participantId, $ticket->id());

            if ($fee === null) {
                continue;
            }

            $amount = $fee->amount();
            $fee->correct($shares[$index], $ticket->periodEnd());

            if ($fee->amount() !== $amount) {
                $changed++;
            }

            if ($fee->version() !== $fee->originalVersion()) {
                $this->fees->save($fee);
            }
        }

        return $changed;
    }

    /**
     * Works the hits out again, in every draw the ticket played before the
     * correction or plays after it.
     *
     * @param array<int, int|null> $coveredBefore
     *
     * @return list<array{drawId: int, drawDate: string}> booked draws somebody has to look at
     */
    private function evaluateAgain(Ticket $ticket, array $coveredBefore): array
    {
        $covered = $this->coveringTickets($ticket->tippYearId());
        $toCheck = [];

        foreach (array_reverse($this->draws->findByTippYear($ticket->tippYearId())) as $draw) {
            $before = $coveredBefore[$draw->id()] ?? null;
            $after = $covered[$draw->id()] ?? null;
            $moved = $before !== $after;
            $booked = $this->draws->bookedWinningsOf($draw->id());

            if ($booked === null) {
                if ($before === $ticket->id() || $after === $ticket->id()) {
                    $this->evaluateRows->of($draw);
                }

                continue;
            }

            $changed = false;

            if ($booked['ticketId'] === $ticket->id()) {
                if (!$ticket->plays($draw->drawDate()) && $booked['total'] > 0.0) {
                    throw new BusinessRuleViolationException(sprintf(
                        'Winnings of %.2f are booked for the draw of %s, which the corrected ticket '
                        . 'does not play. Enter 0.00 there first.',
                        $booked['total'],
                        $draw->drawDate()->format('Y-m-d')
                    ));
                }

                $changed = $this->attributeAgain($ticket, $draw, $booked['total'], $booked['breakdown']);
            }

            if ($moved || $changed) {
                $toCheck[] = ['drawId' => $draw->id(), 'drawDate' => $draw->drawDate()->format('Y-m-d')];
            }
        }

        return $toCheck;
    }

    /**
     * The booked amount over the rows as they are now - what a rebuild does
     * with the same event.
     *
     * @param list<array{winningClass: int, amount: float}> $breakdown
     *
     * @return bool whether a row is in another winning class than before
     */
    private function attributeAgain(Ticket $ticket, Draw $draw, float $total, array $breakdown): bool
    {
        $numbers = $draw->numbers();

        if ($numbers === null) {
            return false;
        }

        $before = $this->winningClassesOf($ticket, $draw);

        $this->draws->clearRowMatches($draw->id());
        $this->draws->saveRowMatches($draw->id(), WinningsDistribution::of(
            $numbers,
            $draw->superzahl(),
            $ticket->superzahl(),
            $this->tickets->snapshotRowsOf($ticket->id()),
            $total,
            $breakdown
        ));

        return $this->winningClassesOf($ticket, $draw) !== $before;
    }

    /** @return array<int, int|null> ticket row id => winning class */
    private function winningClassesOf(Ticket $ticket, Draw $draw): array
    {
        return array_column(
            $this->draws->rowResultsOf($draw->id(), $ticket->id()),
            'winningClass',
            'ticketRowId'
        );
    }

    /** @return array<int, int|null> draw id => the ticket that plays it */
    private function coveringTickets(int $tippYearId): array
    {
        $covering = [];

        foreach ($this->draws->findByTippYear($tippYearId) as $draw) {
            $covering[$draw->id()] = $this->tickets->findCovering($tippYearId, $draw->drawDate())?->id();
        }

        return $covering;
    }
}
