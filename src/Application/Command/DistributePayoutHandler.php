<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Domain\Model\TippYear;
use BettingGame\Domain\ValueObject\PayoutShares;
use DateTimeImmutable;

/**
 * Splits the year's winnings over its members.
 *
 * Who gets what is PayoutShares' business: the winnings evenly, less what
 * somebody still owes. What was owed is settled with that, in the same
 * transaction. That it is not too early for any of it is checked here -
 * the last draw is over and none a ticket played in is missing. The status
 * rule - closed - is the aggregate's. That a year is distributed only
 * once is asked of the payout, because the status alone does not know: it can
 * be set back (B-18), and distributing again from there silently replaced what
 * people had been told. Changing a distribution is B-29, with a reason.
 */
final class DistributePayoutHandler
{
    public function __construct(
        private TippYearRepositoryInterface $tippYears,
        private DrawRepositoryInterface $draws,
        private SettleOpenFees $settleFees,
        private Transaction $transaction
    ) {
    }

    public function handle(DistributePayoutCommand $command, ?DateTimeImmutable $today = null): CommandResult
    {
        if (!$command->confirm) {
            throw new BusinessRuleViolationException(
                'A distribution cannot be undone and has to be confirmed'
            );
        }

        $tippYear = $this->tippYears->find($command->tippYearId);

        if ($tippYear === null) {
            throw new EntityNotFoundException("Tipp year {$command->tippYearId} does not exist");
        }

        if ($this->tippYears->findPayout($command->tippYearId) !== null) {
            throw new BusinessRuleViolationException('This tipp year has already been distributed');
        }

        $tippYear->assertDistributable();

        // What is owed is read, taken off and settled in one transaction. A fee
        // paid by somebody else meanwhile fails on its version and takes the
        // whole distribution back, instead of being charged twice.
        $shares = $this->transaction->run(function () use ($command, $tippYear, $today): PayoutShares {
            $members = $this->tippYears->payoutMembers($command->tippYearId);

            if ($members === []) {
                throw new BusinessRuleViolationException('This tipp year has no members to distribute to');
            }

            $this->assertEveryDrawIsIn($tippYear, $today ?? new DateTimeImmutable());

            $shares = PayoutShares::of($this->draws->winningsPerTicket($command->tippYearId), $members);

            $tippYear->distribute(
                $shares->total(),
                $shares->count(),
                $shares->fullShare(),
                $shares->shares(),
                $command->bookedBy,
                $command->note
            );

            $this->tippYears->save($tippYear);
            $this->settleFees->of($command->tippYearId, $command->bookedBy);

            return $shares;
        });

        return CommandResult::accepted(
            $tippYear->id(),
            sprintf('Distributed %.2f over %d participants', $shares->total(), $shares->count())
        );
    }

    /**
     * Money is shared out once, so everything there is to share has to be
     * known: the year's last draw has taken place, and what the tickets won is
     * recorded for every draw they played in - also for one nobody entered.
     */
    private function assertEveryDrawIsIn(TippYear $tippYear, DateTimeImmutable $today): void
    {
        if (!$tippYear->lastDrawIsOver($today)) {
            throw new BusinessRuleViolationException(sprintf(
                'The last draw of this tipp year is on %s, it is distributed after that',
                $tippYear->lastDrawDay()?->format('Y-m-d') ?? ''
            ));
        }

        $missing = $this->draws->drawDaysWithoutWinnings($tippYear->id());

        if ($missing !== []) {
            throw new BusinessRuleViolationException(sprintf(
                'There are %d draws without recorded winnings, the first on %s',
                count($missing),
                $missing[0]
            ));
        }
    }
}
