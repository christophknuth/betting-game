<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Repository\BetPeriodRepositoryInterface;
use BettingGame\Domain\Repository\BetRowRepositoryInterface;
use BettingGame\Domain\ValueObject\LottoNumbers;
use BettingGame\Support\Row;

/**
 * B-06: who has a row for a period, and which.
 *
 * For the administrator entering them. Without it the only way to learn that
 * somebody already had one was the 409 for trying.
 */
final class GetPeriodBetRowsHandler
{
    public function __construct(
        private BetRowRepositoryInterface $betRows,
        private BetPeriodRepositoryInterface $betPeriods
    ) {
    }

    public function handle(GetPeriodBetRowsQuery $query): QueryResult
    {
        if ($this->betPeriods->find($query->betPeriodId) === null) {
            throw new EntityNotFoundException("Bet period {$query->betPeriodId} does not exist");
        }

        return new QueryResult([
            'betPeriodId' => $query->betPeriodId,
            'betRows' => array_map(
                static fn (array $row): array => [
                    'betRowId' => Row::int($row, 'bet_row_id'),
                    'participantId' => Row::int($row, 'participant_id'),
                    'displayName' => Row::string($row, 'display_name'),
                    'numbers' => LottoNumbers::fromMixed(Row::json($row, 'numbers'))->toArray(),
                    'assignedAt' => Row::string($row, 'assigned_at'),
                ],
                $this->betRows->overviewOf($query->betPeriodId)
            ),
        ]);
    }
}
