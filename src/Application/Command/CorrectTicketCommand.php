<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

/**
 * B-31. States the ticket as it is on the slip, see `Ticket::correct()`.
 */
final class CorrectTicketCommand
{
    /**
     * @param int|null             $durationWeeks null together with the draw days, for a ticket that never had them
     * @param array<int, list<int>> $rows          bet row id => the six numbers on the slip
     */
    public function __construct(
        public readonly int $ticketId,
        public readonly string $periodStart,
        public readonly ?int $durationWeeks,
        public readonly ?string $drawDays,
        public readonly ?int $superzahl = null,
        public readonly ?string $lotteryReference = null,
        public readonly array $rows = []
    ) {
    }
}
