<?php

declare(strict_types=1);

namespace BettingGame\Domain\ValueObject;

use BettingGame\Domain\Exception\BusinessRuleViolationException;

/**
 * Who gets what out of a tipp year (B-13).
 *
 * Two steps, and neither knows about the other.
 *
 * **What somebody won.** Whoever still plays shares in every draw of the year,
 * however many tickets they were on. Somebody who has become inactive shares
 * in the draws of the tickets they were on. Whether they have paid is not
 * asked here: a fee is collected after the ticket went in, so at the first
 * draw hardly anybody has.
 *
 * **What they still owe.** The fees of the year that are open at the end of it
 * are taken off - for everybody alike, still playing or not. It stops at zero:
 * a distribution pays out, it does not send anybody a bill. What is withheld
 * stays with the syndicate, which advanced the ticket; it is not shared out
 * among the others, who paid no more than their own part.
 *
 * What somebody paid too much comes back the same way: a corrected ticket can
 * cost less than was collected for it (B-31), and the surplus is added to the
 * share of whoever paid it. Owing on one ticket and having paid too much for
 * another cancel each other out.
 *
 * Each ticket's winnings are split among the people entitled to that ticket.
 * Tickets with the same people are added up first: that keeps the rounding
 * difference to one per group instead of one per ticket, and where everybody
 * still plays there is one group and the result is the plain even split.
 *
 * Four callers need the same answer - booking the distribution, correcting it,
 * the administrator's overview and the interim figure of B-04.
 *
 * @phpstan-type Share array{participant_id: int, gross_amount: float, outstanding_fees: float,
 *     credited_fees: float, amount: float}
 * @phpstan-type Member array{participantId: int, active: bool, ticketIds: list<int>, outstandingFees: float,
 *     creditedFees: float}
 */
final class PayoutShares
{
    /**
     * @param list<Share> $shares
     */
    private function __construct(
        private float $total,
        private array $shares,
        private float $fullShare
    ) {
    }

    /**
     * @param array<int, float> $winningsPerTicket ticket id => what it won over the year
     * @param list<Member>      $members
     *
     * @throws BusinessRuleViolationException when a ticket won something and
     *     nobody is entitled to it
     */
    public static function of(array $winningsPerTicket, array $members): self
    {
        /** @var array<string, array{positions: list<int>, cents: int}> $groups */
        $groups = [];
        $totalCents = 0;

        foreach ($winningsPerTicket as $ticketId => $amount) {
            $cents = self::cents($amount);

            if ($cents === 0) {
                continue;
            }

            $positions = [];
            foreach ($members as $position => $member) {
                if ($member['active'] || in_array($ticketId, $member['ticketIds'], true)) {
                    $positions[] = $position;
                }
            }

            if ($positions === []) {
                throw new BusinessRuleViolationException(
                    sprintf('Nobody is entitled to the winnings of ticket %d', $ticketId)
                );
            }

            $key = implode(',', $positions);
            $groups[$key] ??= ['positions' => $positions, 'cents' => 0];
            $groups[$key]['cents'] += $cents;
            $totalCents += $cents;
        }

        $centsOf = array_fill(0, count($members), 0);
        foreach ($groups as $group) {
            $split = EvenSplit::of((float) $group['cents'] / 100, count($group['positions']));

            foreach ($group['positions'] as $index => $position) {
                $centsOf[$position] += self::cents($split[$index]);
            }
        }

        // The nominal share: what somebody who played the whole year won. The
        // first participant can be a cent or so above it, so the last one is
        // the honest figure.
        $shares = [];
        $fullShare = 0.0;
        foreach ($members as $position => $member) {
            $gross = (float) $centsOf[$position] / 100;
            $net = max(
                0,
                $centsOf[$position] + self::cents($member['creditedFees']) - self::cents($member['outstandingFees'])
            );

            $shares[] = [
                'participant_id' => $member['participantId'],
                'gross_amount' => $gross,
                'outstanding_fees' => $member['outstandingFees'],
                'credited_fees' => $member['creditedFees'],
                'amount' => (float) $net / 100,
            ];

            if ($member['active']) {
                $fullShare = $gross;
            }
        }

        return new self((float) $totalCents / 100, $shares, $fullShare);
    }

    /** What the year won. More than is paid out where fees are still open. */
    public function total(): float
    {
        return $this->total;
    }

    /** @return list<Share> everybody, a share of 0.00 included */
    public function shares(): array
    {
        return $this->shares;
    }

    public function count(): int
    {
        return count($this->shares);
    }

    /** What an active member won, without the rounding difference. */
    public function fullShare(): float
    {
        return $this->fullShare;
    }

    /**
     * Null for somebody who is not a member of the year.
     *
     * @return Share|null
     */
    public function shareOf(int $participantId): ?array
    {
        foreach ($this->shares as $share) {
            if ($share['participant_id'] === $participantId) {
                return $share;
            }
        }

        return null;
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
