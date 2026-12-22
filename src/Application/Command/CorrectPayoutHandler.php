<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Exception\InvalidArgumentException;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\FeeRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Domain\ValueObject\PayoutShares;
use BettingGame\Domain\ValueObject\WinningStatement;
use BettingGame\Support\Row;
use DateTimeImmutable;

/**
 * B-29: a mistake in the distribution, put right with a reason.
 *
 * Three things can have been wrong. A draw's winnings, or a payment nobody had
 * booked, so that a fee was taken off although it was paid - both come along
 * and are booked here, because once a year is distributed this is the only
 * place they can be. Or somebody was marked inactive who was not. Then nothing
 * comes along, and working the shares out again is the whole correction.
 *
 * Either way the shares are computed from scratch, by the same rule as the
 * first time. Nobody types in a share.
 */
final class CorrectPayoutHandler
{
    public function __construct(
        private TippYearRepositoryInterface $tippYears,
        private DrawRepositoryInterface $draws,
        private BookDrawWinnings $bookWinnings,
        private FeeRepositoryInterface $fees,
        private SettleOpenFees $settleFees,
        private Transaction $transaction
    ) {
    }

    public function handle(CorrectPayoutCommand $command): CommandResult
    {
        $tippYear = $this->tippYears->find($command->tippYearId);

        if ($tippYear === null) {
            throw new EntityNotFoundException("Tipp year {$command->tippYearId} does not exist");
        }

        $payout = $this->tippYears->findPayout($command->tippYearId);

        if ($payout === null) {
            throw new BusinessRuleViolationException('This tipp year has not been distributed yet');
        }

        $previousTotal = Row::float($payout, 'total_winnings');
        $previousShares = $this->tippYears->payoutSharesOf($command->tippYearId);

        // The winnings, the payments and the shares cut from them, or none of
        // it: one draw that does not belong here takes the ones before it back
        // with it.
        $shares = $this->transaction->run(
            function () use ($command, $tippYear, $previousTotal, $previousShares): PayoutShares {
                $drawIds = $this->bookWinnings($command);
                $feeIds = $this->bookPayments($command);
                $shares = PayoutShares::of(
                    $this->draws->winningsPerTicket($command->tippYearId),
                    $this->tippYears->payoutMembers($command->tippYearId)
                );

                // With winnings in hand identical shares are still a correction:
                // what one draw won too much, another may have won too little.
                if ($drawIds === [] && $feeIds === [] && $shares->shares() === $previousShares) {
                    throw new BusinessRuleViolationException(
                        'The corrected distribution is identical to the current one'
                    );
                }

                $tippYear->correctPayout(
                    $shares,
                    $previousTotal,
                    $previousShares,
                    $drawIds,
                    $command->reason,
                    $command->bookedBy,
                    $feeIds
                );
                $this->tippYears->save($tippYear);
                $this->settleFees->of($command->tippYearId, $command->bookedBy);

                return $shares;
            }
        );

        return CommandResult::accepted(
            $tippYear->id(),
            sprintf(
                'Distribution corrected from %.2f to %.2f over %d participants',
                $previousTotal,
                $shares->total(),
                $shares->count()
            )
        );
    }

    /** @return list<int> the draws that were corrected */
    private function bookWinnings(CorrectPayoutCommand $command): array
    {
        $drawIds = [];

        foreach ($command->winnings as $winnings) {
            if (in_array($winnings->drawId, $drawIds, true)) {
                throw new InvalidArgumentException("Draw {$winnings->drawId} is listed twice");
            }

            $statement = WinningStatement::of($winnings->totalAmount, $winnings->winningClasses);
            $draw = $this->draws->find($winnings->drawId);

            if ($draw === null) {
                throw new EntityNotFoundException("Draw {$winnings->drawId} does not exist");
            }

            if ($draw->tippYearId() !== $command->tippYearId) {
                throw new BusinessRuleViolationException(
                    "Draw {$winnings->drawId} does not belong to tipp year {$command->tippYearId}"
                );
            }

            $this->bookWinnings->of($draw, $statement);
            $drawIds[] = $winnings->drawId;
        }

        return $drawIds;
    }

    /** @return list<int> the fees that turned out to be paid */
    private function bookPayments(CorrectPayoutCommand $command): array
    {
        $feeIds = [];

        foreach ($command->payments as $payment) {
            if (in_array($payment->feeId, $feeIds, true)) {
                throw new InvalidArgumentException("Fee {$payment->feeId} is listed twice");
            }

            $fee = $this->fees->find($payment->feeId);

            if ($fee === null) {
                throw new EntityNotFoundException("Fee {$payment->feeId} does not exist");
            }

            if ($this->fees->tippYearOf($fee) !== $command->tippYearId) {
                throw new BusinessRuleViolationException(
                    "Fee {$payment->feeId} does not belong to tipp year {$command->tippYearId}"
                );
            }

            $fee->correctToPaid(new DateTimeImmutable($payment->paidAt), $command->bookedBy);
            $this->fees->save($fee);
            $feeIds[] = $payment->feeId;
        }

        return $feeIds;
    }
}
