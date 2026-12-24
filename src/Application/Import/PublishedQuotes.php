<?php

declare(strict_types=1);

namespace BettingGame\Application\Import;

use DateTimeImmutable;

/** B-32: what one row of each winning class was paid in a draw. */
final class PublishedQuotes
{
    /** @param array<int, float> $amounts winning class => amount, 0.00 where nobody won */
    public function __construct(
        public readonly DateTimeImmutable $date,
        public readonly array $amounts
    ) {
    }
}
