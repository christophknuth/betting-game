<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Repository\DrawImportRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;

/**
 * B-32: the imported quotes of a year's draws.
 *
 * For the administrator only, and not part of the draws every member reads: as
 * long as nobody has confirmed them they are a suggestion and not a result.
 */
final class GetDrawQuotesHandler
{
    public function __construct(
        private DrawImportRepositoryInterface $imports,
        private TippYearRepositoryInterface $tippYears
    ) {
    }

    public function handle(GetDrawQuotesQuery $query): QueryResult
    {
        $tippYear = $this->tippYears->find($query->tippYearId);

        if ($tippYear === null) {
            throw new EntityNotFoundException("Tipp year {$query->tippYearId} does not exist");
        }

        return new QueryResult([
            'tippYearId' => $query->tippYearId,
            'quotes' => array_map(
                static fn (array $quote): array => [
                    'drawDate' => $quote['drawDate'],
                    'fetchedAt' => $quote['fetchedAt']->format('c'),
                    // The shape B-23 takes them in
                    'winningClasses' => array_map(
                        static fn (int $class, float $amount): array => [
                            'winningClass' => $class,
                            'amountPerRow' => $amount,
                        ],
                        array_keys($quote['amounts']),
                        array_values($quote['amounts'])
                    ),
                ],
                $this->imports->quotesWithin($tippYear->range())
            ),
        ]);
    }
}
