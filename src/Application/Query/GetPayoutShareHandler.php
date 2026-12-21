<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Domain\ValueObject\PayoutShares;
use BettingGame\Support\Row;
use DateTimeImmutable;

/**
 * Before the distribution there is no share - only a running total.
 *
 * The API says so explicitly: `amount` stays null until the payout is booked,
 * and `provisionalAmount` is the interim figure. Keeping them apart matters,
 * because the provisional one still moves with every draw.
 */
final class GetPayoutShareHandler
{
    public function __construct(
        private TippYearRepositoryInterface $tippYears,
        private DrawRepositoryInterface $draws
    ) {
    }

    public function handle(GetPayoutShareQuery $query, ?DateTimeImmutable $today = null): QueryResult
    {
        $tippYear = $query->tippYearId !== null
            ? $this->tippYears->find($query->tippYearId)
            : $this->tippYears->findCovering($today ?? new DateTimeImmutable());

        if ($tippYear === null) {
            throw new EntityNotFoundException('No such tipp year');
        }

        $share = $this->tippYears->payoutShareOf($tippYear->id(), $query->participantId);

        if ($share !== null) {
            return new QueryResult([
                'tippYearId' => $tippYear->id(),
                'tippYearName' => $tippYear->name(),
                'tippYearStatus' => $tippYear->status()->value(),
                // What was distributed, not what the draws add up to today: the
                // share below was cut from this figure and from no other.
                'totalWinnings' => Row::float($share, 'total_winnings'),
                'participantCount' => Row::int($share, 'participant_count'),
                'amount' => Row::float($share, 'amount'),
                'provisionalAmount' => null,
                'paymentStatus' => Row::string($share, 'payment_status'),
                'distributedAt' => Row::nullableString($share, 'distributed_at'),
            ]);
        }

        $members = $this->tippYears->payoutMembers($tippYear->id());

        return new QueryResult([
            'tippYearId' => $tippYear->id(),
            'tippYearName' => $tippYear->name(),
            'tippYearStatus' => $tippYear->status()->value(),
            'totalWinnings' => $this->draws->totalWinnings($tippYear->id()),
            'participantCount' => $members === [] ? null : count($members),
            'amount' => null,
            'provisionalAmount' => $this->provisionalAmount($tippYear->id(), $query->participantId, $members),
            'paymentStatus' => null,
            'distributedAt' => null,
        ]);
    }

    /**
     * Computed the same way the real distribution will be, so the interim
     * figure does not jump when the payout is finally booked.
     *
     * @param list<array{participantId: int, active: bool, settledTicketIds: list<int>}> $members
     */
    private function provisionalAmount(int $tippYearId, int $participantId, array $members): ?float
    {
        try {
            return PayoutShares::of($this->draws->winningsPerTicket($tippYearId), $members)
                ->amountFor($participantId);
        } catch (BusinessRuleViolationException) {
            // A ticket nobody is entitled to stops the distribution, and there
            // somebody has to act. Here it only means there is no figure yet.
            return null;
        }
    }
}
