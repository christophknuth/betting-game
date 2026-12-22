<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

/** B-19: which tipp year runs next; null takes the successor away again. */
final class AssignSuccessorCommand
{
    public function __construct(
        public readonly int $tippYearId,
        public readonly ?int $successorId
    ) {
    }
}
