<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

/** B-13: the administrator's view of a year's distribution, booked or not. */
final class GetPayoutQuery
{
    public function __construct(
        public readonly int $tippYearId
    ) {
    }
}
