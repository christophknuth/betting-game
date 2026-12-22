<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Model\TippYear;

/**
 * B-20: what has to change today.
 *
 * It carries the years as they were when somebody looked. Their versions are
 * what tells two runs apart that looked at the same moment.
 */
final class TurnOfYear
{
    /**
     * @param TippYear|null $ending   expired and still running
     * @param TippYear|null $starting its successor, ready to run
     * @param TippYear|null $waiting  a successor whose time has come, but that
     *     has no bet periods - it would take tickets nobody has a row for
     */
    public function __construct(
        public readonly ?TippYear $ending = null,
        public readonly ?TippYear $starting = null,
        public readonly ?TippYear $waiting = null
    ) {
    }

    public function isDue(): bool
    {
        return $this->ending !== null || $this->starting !== null;
    }
}
