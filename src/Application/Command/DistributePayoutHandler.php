<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Domain\ValueObject\PayoutShares;

/**
 * Splits the year's winnings over its members.
 *
 * Who is entitled to what is PayoutShares' business: evenly among those who
 * still play, and for somebody who left only the draws they paid for. The
 * status rule - closed - is the aggregate's. That a year is distributed only
 * once is asked of the payout, because the status alone does not know: it can
 * be set back (B-18), and distributing again from there silently replaced what
 * people had been told. Changing a distribution is B-29, with a reason.
 */
final class DistributePayoutHandler
{
    public function __construct(
        private TippYearRepositoryInterface $tippYears,
        private DrawRepositoryInterface $draws
    ) {
    }

    public function handle(DistributePayoutCommand $command): CommandResult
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

        $members = $this->tippYears->payoutMembers($command->tippYearId);

        if ($members === []) {
            throw new BusinessRuleViolationException('This tipp year has no members to distribute to');
        }

        $shares = PayoutShares::of($this->draws->winningsPerTicket($command->tippYearId), $members);

        $tippYear->distribute(
            $shares->total(),
            $shares->count(),
            $shares->fullShare(),
            $shares->shares(),
            $command->bookedBy
        );

        $this->tippYears->save($tippYear);

        return CommandResult::accepted(
            $tippYear->id(),
            sprintf('Distributed %.2f over %d participants', $shares->total(), $shares->count())
        );
    }
}
