<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Repository\TicketRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Support\Row;

/**
 * B-30: the tickets of a year with what is printed on them.
 *
 * GetDrawsHandler shows the same rows, but under a draw - and by the time there
 * is one, the numbers have been played. This is for looking at them before.
 */
final class GetTicketsHandler
{
    public function __construct(
        private TicketRepositoryInterface $tickets,
        private TippYearRepositoryInterface $tippYears
    ) {
    }

    public function handle(GetTicketsQuery $query): QueryResult
    {
        if ($this->tippYears->find($query->tippYearId) === null) {
            throw new EntityNotFoundException("Tipp year {$query->tippYearId} does not exist");
        }

        $rows = $this->tickets->rowsByTicket($query->tippYearId);
        $tickets = [];

        foreach ($this->tickets->findByTippYear($query->tippYearId) as $ticket) {
            $ticketId = Row::int($ticket, 'ticket_id');

            $tickets[] = [
                'ticketId' => $ticketId,
                'periodStart' => Row::string($ticket, 'period_start'),
                'periodEnd' => Row::string($ticket, 'period_end'),
                // Null on the tickets from before the Laufzeit was recorded
                'durationWeeks' => Row::nullableInt($ticket, 'duration_weeks'),
                'drawDays' => Row::nullableString($ticket, 'draw_days'),
                'drawCount' => Row::int($ticket, 'draw_count'),
                'lotteryReference' => Row::nullableString($ticket, 'lottery_reference'),
                'superzahl' => Row::nullableInt($ticket, 'superzahl'),
                'processingFee' => Row::float($ticket, 'processing_fee'),
                'totalCost' => Row::float($ticket, 'total_cost'),
                'status' => Row::string($ticket, 'status'),
                'rows' => $rows[$ticketId] ?? [],
            ];
        }

        return new QueryResult(['tippYearId' => $query->tippYearId, 'tickets' => $tickets]);
    }
}
