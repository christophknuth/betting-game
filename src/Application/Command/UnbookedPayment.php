<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

/** B-29: a fee that had been paid before the distribution took it off. */
final class UnbookedPayment
{
    public function __construct(
        public readonly int $feeId,
        public readonly string $paidAt
    ) {
    }
}
