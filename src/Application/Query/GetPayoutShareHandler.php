<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Model\TippYear;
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
 *
 * @phpstan-import-type Share from PayoutShares
 * @phpstan-import-type Member from PayoutShares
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
            : $this->currentYearOf($query->participantId, $today ?? new DateTimeImmutable());

        if ($tippYear === null) {
            throw new EntityNotFoundException(
                $query->tippYearId !== null ? 'No such tipp year' : 'No membership in the current tipp year'
            );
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
                'grossAmount' => Row::float($share, 'gross_amount'),
                'outstandingFees' => Row::float($share, 'outstanding_fees'),
                'creditedFees' => Row::float($share, 'credited_fees'),
                'amount' => Row::float($share, 'amount'),
                'provisionalAmount' => null,
                'paymentStatus' => Row::string($share, 'payment_status'),
                'distributedAt' => Row::nullableString($share, 'distributed_at'),
            ]);
        }

        $members = $this->tippYears->payoutMembers($tippYear->id());
        $expected = $this->expectedShare($tippYear->id(), $query->participantId, $members);

        return new QueryResult([
            'tippYearId' => $tippYear->id(),
            'tippYearName' => $tippYear->name(),
            'tippYearStatus' => $tippYear->status()->value(),
            'totalWinnings' => $this->draws->totalWinnings($tippYear->id()),
            'participantCount' => $members === [] ? null : count($members),
            // Both are said, because the difference is what needs explaining:
            // the share is smaller than what was won, and this is by how much.
            'grossAmount' => $expected['gross_amount'] ?? null,
            'outstandingFees' => $expected['outstanding_fees'] ?? null,
            'creditedFees' => $expected['credited_fees'] ?? null,
            'amount' => null,
            'provisionalAmount' => $expected['amount'] ?? null,
            'paymentStatus' => null,
            'distributedAt' => null,
        ]);
    }

    /**
     * The year today lies in, where the participant plays it.
     *
     * Where they do not, that is the same answer as no year at all: they asked
     * for theirs, and what somebody else's year has won is not part of it.
     */
    private function currentYearOf(int $participantId, DateTimeImmutable $today): ?TippYear
    {
        $tippYear = $this->tippYears->findCovering($today);

        return $tippYear !== null && $this->tippYears->hasPlayed($tippYear->id(), $participantId) ? $tippYear : null;
    }

    /**
     * Computed the same way the real distribution will be, so the interim
     * figure does not jump when the payout is finally booked.
     *
     * @param list<Member> $members
     *
     * @return Share|null
     */
    private function expectedShare(int $tippYearId, int $participantId, array $members): ?array
    {
        try {
            return PayoutShares::of($this->draws->winningsPerTicket($tippYearId), $members)
                ->shareOf($participantId);
        } catch (BusinessRuleViolationException) {
            // A ticket nobody is entitled to stops the distribution, and there
            // somebody has to act. Here it only means there is no figure yet.
            return null;
        }
    }
}
