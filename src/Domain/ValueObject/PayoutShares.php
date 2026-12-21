<?php

declare(strict_types=1);

namespace BettingGame\Domain\ValueObject;

use BettingGame\Domain\Exception\BusinessRuleViolationException;

/**
 * Who gets what out of a tipp year (B-13).
 *
 * **Whoever still plays shares in every draw of the year**, however many
 * tickets they were on and whatever they have paid - that is the syndicate's
 * rule, and an open fee is collected, not set off. **Somebody who has become
 * inactive shares only in the draws they paid for**: those of the tickets whose
 * fee is settled. A waived fee is settled, because the syndicate decided not to
 * ask for it.
 *
 * So the year cannot be split in one go. Each ticket's winnings are split among
 * the people entitled to that ticket. Tickets with the same people are added up
 * first: that keeps the rounding difference to one per group instead of one per
 * ticket, and where everybody still plays there is one group and the result is
 * the plain even split.
 *
 * Three callers need the same answer - booking the distribution, correcting it
 * and the interim figure B-04 shows during the year.
 */
final class PayoutShares
{
    /**
     * @param list<array{participant_id: int, amount: float}> $shares
     */
    private function __construct(
        private float $total,
        private array $shares,
        private float $fullShare
    ) {
    }

    /**
     * @param array<int, float> $winningsPerTicket ticket id => what it won over the year
     * @param list<array{participantId: int, active: bool, settledTicketIds: list<int>}> $members
     *
     * @throws BusinessRuleViolationException when a ticket won something and
     *     nobody is entitled to it - everybody on it left without paying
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
                if ($member['active'] || in_array($ticketId, $member['settledTicketIds'], true)) {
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

        // The nominal share: what somebody who played the whole year gets. The
        // first participant can be a cent or so above it, so the last one is
        // the honest figure.
        $shares = [];
        $fullShare = 0.0;
        foreach ($members as $position => $member) {
            $amount = (float) $centsOf[$position] / 100;
            $shares[] = ['participant_id' => $member['participantId'], 'amount' => $amount];

            if ($member['active']) {
                $fullShare = $amount;
            }
        }

        return new self((float) $totalCents / 100, $shares, $fullShare);
    }

    public function total(): float
    {
        return $this->total;
    }

    /** @return list<array{participant_id: int, amount: float}> everybody, a share of 0.00 included */
    public function shares(): array
    {
        return $this->shares;
    }

    public function count(): int
    {
        return count($this->shares);
    }

    /** What an active member gets, without the rounding difference. */
    public function fullShare(): float
    {
        return $this->fullShare;
    }

    /** Null for somebody who is not a member of the year. */
    public function amountFor(int $participantId): ?float
    {
        foreach ($this->shares as $share) {
            if ($share['participant_id'] === $participantId) {
                return $share['amount'];
            }
        }

        return null;
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
