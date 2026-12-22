<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

final class GetTicketsQuery
{
    public function __construct(public readonly int $tippYearId)
    {
    }
}
