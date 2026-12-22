<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Model\TippYear;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;

/**
 * B-19: settles which tipp year follows this one.
 *
 * Nothing starts by it. The change itself is B-20 and happens once this year is
 * over. That a year follows at most one other is not checked here, because two
 * requests at once would both pass: the unique key on `successor_id` decides.
 */
final class AssignSuccessorHandler
{
    public function __construct(
        private TippYearRepositoryInterface $tippYears
    ) {
    }

    public function handle(AssignSuccessorCommand $command): CommandResult
    {
        $tippYear = $this->yearOf($command->tippYearId);
        $current = $tippYear->successorId();
        $successor = $command->successorId === null ? null : $this->yearOf($command->successorId);

        $tippYear->assignSuccessor($successor, $current === null ? null : $this->tippYears->find($current));
        $this->tippYears->save($tippYear);

        return CommandResult::accepted(
            $tippYear->id(),
            $successor === null ? 'Successor removed' : sprintf('%s follows %s', $successor->name(), $tippYear->name())
        );
    }

    private function yearOf(int $id): TippYear
    {
        return $this->tippYears->find($id)
            ?? throw new EntityNotFoundException("Tipp year $id does not exist");
    }
}
