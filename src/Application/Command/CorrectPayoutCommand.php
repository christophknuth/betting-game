<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

/** B-29: put a booked distribution right. */
final class CorrectPayoutCommand
{
    /**
     * @param list<RecordDrawWinningsCommand> $winnings the draws whose winnings
     *     were wrong, as they should have been recorded; empty where only the
     *     shares are to be worked out again
     * @param list<UnbookedPayment> $payments fees that had been paid before the
     *     distribution and were taken off a share all the same
     */
    public function __construct(
        public readonly int $tippYearId,
        public readonly string $reason,
        public readonly array $winnings = [],
        public readonly ?string $bookedBy = null,
        public readonly array $payments = []
    ) {
    }
}
