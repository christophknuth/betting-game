<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Repository\BetPeriodRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use DateTimeImmutable;

/**
 * B-20: an expired tipp year ends and its successor starts.
 *
 * Looking and changing are two steps, so that a run with nothing to do leaves
 * no trace - it comes around every night, and one day of the year matters.
 *
 * The change is the one an administrator would make (B-18), with the same
 * events and under the same unique key for "only one year runs". Both halves
 * are one transaction. Distributing the winnings is not part of it: that asks
 * for a confirmation (B-13), and a machine has none to give.
 *
 * A successor that could not start then is picked up later, as soon as nothing
 * keeps it any more. That covers the periods somebody forgot and the successor
 * that was only assigned after the year had ended.
 */
final class TurnOfYearHandler
{
    public function __construct(
        private TippYearRepositoryInterface $tippYears,
        private BetPeriodRepositoryInterface $betPeriods,
        private Transaction $transaction
    ) {
    }

    public function due(DateTimeImmutable $today): TurnOfYear
    {
        $running = $this->tippYears->findRunning();

        if ($running !== null && !$running->isOver($today)) {
            return new TurnOfYear();
        }

        $next = $this->tippYears->findWaitingSuccessor($today);

        if ($next !== null && $this->betPeriods->findByTippYear($next->id()) === []) {
            return new TurnOfYear(ending: $running, waiting: $next);
        }

        return new TurnOfYear(ending: $running, starting: $next);
    }

    public function handle(TurnOfYear $turn): CommandResult
    {
        // In this order: the unique key allows one running year at a time
        $this->transaction->run(function () use ($turn): void {
            if ($turn->ending !== null) {
                $turn->ending->close();
                $this->tippYears->save($turn->ending);
            }

            if ($turn->starting !== null) {
                $turn->starting->start();
                $this->tippYears->save($turn->starting);
            }
        });

        $done = [];
        if ($turn->ending !== null) {
            $done[] = "{$turn->ending->name()} closed";
        }
        if ($turn->starting !== null) {
            $done[] = "{$turn->starting->name()} started";
        }

        return CommandResult::accepted(
            ($turn->ending ?? $turn->starting)?->id(),
            implode(', ', $done)
        );
    }
}
