<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Domain\ValueObject\WinningStatement;

/**
 * B-09: the administrator types what the statement says, and BookDrawWinnings
 * works out which rows produced it and what that comes to.
 *
 * **Not once the year has been distributed.** The shares were cut from these
 * figures; changing one of them on its own left every participant looking at a
 * total their share did not come from. The way to do both is B-29.
 */
final class RecordDrawWinningsHandler
{
    public function __construct(
        private DrawRepositoryInterface $draws,
        private TippYearRepositoryInterface $tippYears,
        private BookDrawWinnings $bookWinnings
    ) {
    }

    public function handle(RecordDrawWinningsCommand $command): CommandResult
    {
        // The shape of the statement is checked before anything is loaded: a
        // total sent alongside the amounts per class is not a fact about this
        // draw, it is a bad request. What it comes to needs the rows and is
        // settled further down.
        $statement = WinningStatement::of($command->totalAmount, $command->winningClasses);

        $draw = $this->draws->find($command->drawId);

        if ($draw === null) {
            throw new EntityNotFoundException("Draw {$command->drawId} does not exist");
        }

        // Asked of the distribution and not of the status: a year can be set
        // back to `closed` (B-18), and what was paid out is still paid out.
        if ($this->tippYears->findPayout($draw->tippYearId()) !== null) {
            throw new BusinessRuleViolationException(
                'This tipp year has been distributed, its winnings change only by correcting the distribution'
            );
        }

        return CommandResult::accepted($draw->id(), $this->bookWinnings->of($draw, $statement));
    }
}
