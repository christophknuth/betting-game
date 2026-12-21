<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Model\Draw;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\TicketRepositoryInterface;
use BettingGame\Domain\Service\WinningsDistribution;
use BettingGame\Domain\ValueObject\DrawWinnings;
use BettingGame\Domain\ValueObject\WinningStatement;

/**
 * Books what the ticket won in one draw.
 *
 * Two commands do this: recording the winnings (B-09), and correcting a
 * distribution whose figures were wrong (B-29). It sits in its own class for
 * the reason EvaluateDrawRows does - two implementations of "which rows, and
 * what does that come to" drift into two different amounts.
 *
 * Class by class, the statement gives what *one* row of a class was paid. The
 * ticket's own rows decide the rest: how many of them landed in each class, and
 * therefore the total. Nobody multiplies anything by hand, and no figure can be
 * entered that the rows do not support.
 *
 * The evaluation runs against the row snapshots on the ticket, not against the
 * current bet rows: a row corrected after submission did not take part in this
 * draw with its new numbers.
 *
 * Since B-22 the same matches already exist, worked out when the draw was
 * recorded and carrying no amounts. They are recomputed rather than updated in
 * place: the hits are a function of the numbers and cannot have changed, and
 * recomputing is also the path that catches up a draw recorded before its
 * ticket was handed in.
 *
 * **An evaluated draw may be recorded again**, and that is deliberate - a
 * statement read wrongly is corrected here, which is also where B-28 sends a
 * draw whose figures were wrong rather than its numbers. Every recording
 * replaces the one before it: one draw, one result.
 */
final class BookDrawWinnings
{
    public function __construct(
        private DrawRepositoryInterface $draws,
        private TicketRepositoryInterface $tickets,
        private Transaction $transaction
    ) {
    }

    /** Returns what happened, in the words the command answers with. */
    public function of(Draw $draw, WinningStatement $statement): string
    {
        $drawnNumbers = $draw->numbers();

        if ($drawnNumbers === null) {
            throw new BusinessRuleViolationException('The draw has no numbers yet');
        }

        $ticket = $this->tickets->findCovering($draw->tippYearId(), $draw->drawDate());

        if ($ticket === null) {
            throw new BusinessRuleViolationException(
                sprintf('No ticket covers the draw of %s', $draw->drawDate()->format('Y-m-d'))
            );
        }

        $rows = $this->tickets->snapshotRowsOf($ticket->id());

        // The step the amounts per class were missing: how many of this
        // ticket's rows landed in each of them. Only with that does a Quote
        // become an amount.
        $winnings = $statement->settle(WinningsDistribution::rowsPerClass(
            $drawnNumbers,
            $draw->superzahl(),
            $ticket->superzahl(),
            $rows
        ));

        $matches = WinningsDistribution::of(
            $drawnNumbers,
            $draw->superzahl(),
            $ticket->superzahl(),
            $rows,
            $winnings->total(),
            $winnings->breakdown()
        );

        $draw->recordWinnings($ticket->id(), $winnings->total(), $this->classSummary($winnings));

        // The total and its attribution to the rows are one booking. The rows
        // are cleared before they are written again, so a failure in between
        // would otherwise leave an evaluated draw without a single hit.
        $this->transaction->run(function () use ($draw, $matches): void {
            $this->draws->save($draw);

            // Winnings may be recorded again to correct them, and this run
            // works the covering ticket out afresh - where two tickets overlap
            // it can be another one than last time. Its rows are not the rows
            // written before, so recomputing would leave those behind rather
            // than replace them.
            $this->draws->clearRowMatches($draw->id());
            $this->draws->saveRowMatches($draw->id(), $matches);
        });

        return sprintf('Winnings of %.2f recorded for ticket %d', $winnings->total(), $ticket->id());
    }

    /**
     * The classes as they go into the event, so a rebuild can reproduce the
     * same attribution.
     *
     * What was typed (`amount_per_row`), what it applied to (`row_count`) and
     * what came of it (`amount`) are all three recorded. The attribution only
     * needs the last one - the other two are what makes the entry readable next
     * to the statement it came from, years later.
     *
     * @return list<array<string, mixed>>
     */
    private function classSummary(DrawWinnings $winnings): array
    {
        $summary = [];

        foreach ($winnings->classes() as $class) {
            $summary[] = [
                'winning_class' => $class['winningClass'],
                'amount_per_row' => $class['amountPerRow'],
                'row_count' => $class['rowCount'],
                'amount' => $class['amount'],
            ];
        }

        return $summary;
    }
}
