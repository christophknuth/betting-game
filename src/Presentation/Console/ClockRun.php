<?php

declare(strict_types=1);

namespace BettingGame\Presentation\Console;

use DateTimeImmutable;

/**
 * Everything that is due without anybody asking for it (B-20, B-32).
 *
 * Each of them decides by itself whether there is something to do. That makes
 * it safe to run at any time, and a run that was missed is made up for by the
 * next one.
 */
final class ClockRun
{
    /** @param DrawImportRun|null $imports null while the import is switched off */
    public function __construct(
        private TurnOfYearRun $turnOfYear,
        private ?DrawImportRun $imports
    ) {
    }

    /** @param callable(string): void $say is told what happened, a sentence at a time */
    public function run(DateTimeImmutable $now, callable $say): void
    {
        try {
            $say($this->turnOfYear->run($now));
        } finally {
            // Also when the turn of the year failed: a draw is published once,
            // and by the time that is repaired its numbers may be gone.
            foreach ($this->imports?->run($now) ?? [] as $message) {
                $say($message);
            }
        }
    }
}
