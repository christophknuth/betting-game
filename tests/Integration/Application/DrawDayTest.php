<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Application;

use BettingGame\Application\Command\AddMemberCommand;
use BettingGame\Application\Command\AssignBetRowCommand;
use BettingGame\Application\Command\CreateBetPeriodCommand;
use BettingGame\Application\Command\CreateTippYearCommand;
use BettingGame\Application\Command\RecordDrawCommand;
use BettingGame\Application\Command\RecordDrawWinningsCommand;
use BettingGame\Application\Command\SubmitTicketCommand;
use BettingGame\Application\Query\GetDrawsQuery;
use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\ValueObject\DrawSchedule;
use BettingGame\Support\Row;

/**
 * A ticket plays the draw days it was handed in for, and no others.
 *
 * The draw days decided what a ticket cost and then nothing any more: which
 * ticket a draw belonged to was asked of the period alone. A slip for
 * Wednesdays was evaluated on Saturdays and had their winnings booked to it -
 * and handed in after a Saturday slip, it took that one's draws away.
 *
 * Three places answer the question - the write path, the query behind B-05 and
 * the projector - and every test here that can asks all three.
 */
final class DrawDayTest extends ApplicationTestCase
{
    private const WEDNESDAY = '2026-01-14';
    private const SATURDAY = '2026-01-17';

    private int $tippYearId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->givenParticipant(7, 'Anna');

        $year = $this->createTippYear()->handle(
            new CreateTippYearCommand('Tippjahr 2026', '2026-01-01', '2026-12-31', 1.20)
        );
        self::assertNotNull($year->resourceId);
        $this->tippYearId = $year->resourceId;

        $period = $this->createBetPeriod()->handle(
            new CreateBetPeriodCommand($this->tippYearId, '2026', '2026-01-01', '2026-12-31')
        );
        self::assertNotNull($period->resourceId);

        $this->addMember()->handle(new AddMemberCommand($this->tippYearId, 7));
        $this->assignBetRow()->handle(new AssignBetRowCommand(7, $period->resourceId, [3, 12, 19, 27, 33, 45]));
        $this->startTippYear($this->tippYearId);
    }

    public function testAWednesdayTicketTakesNoPartInASaturdayDraw(): void
    {
        $this->givenATicket('2026-01-01', DrawSchedule::WEDNESDAY);
        $drawId = $this->givenADraw(self::SATURDAY);

        self::assertSame([], $this->ticketsEvaluatedFor($drawId));
        self::assertNull($this->ticketShownFor($drawId));
    }

    public function testASaturdayTicketTakesNoPartInAWednesdayDraw(): void
    {
        $this->givenATicket('2026-01-01', DrawSchedule::SATURDAY);
        $drawId = $this->givenADraw(self::WEDNESDAY);

        self::assertSame([], $this->ticketsEvaluatedFor($drawId));
        self::assertNull($this->ticketShownFor($drawId));
    }

    public function testNoWinningsAreBookedToATicketThatDidNotPlay(): void
    {
        $this->givenATicket('2026-01-01', DrawSchedule::WEDNESDAY);
        $drawId = $this->givenADraw(self::SATURDAY);

        $this->expectException(BusinessRuleViolationException::class);
        $this->expectExceptionMessage('No ticket covers the draw of ' . self::SATURDAY);

        $this->recordDrawWinnings()->handle(new RecordDrawWinningsCommand($drawId, 100.00));
    }

    /**
     * "The one handed in last wins" only decides between tickets that play that
     * day. Two slips, one per draw day, are an ordinary way to run a syndicate.
     */
    public function testOfTwoOverlappingTicketsTheOnePlayingThatDayCounts(): void
    {
        $saturdays = $this->givenATicket('2026-01-01', DrawSchedule::SATURDAY);
        $wednesdays = $this->givenATicket('2026-01-02', DrawSchedule::WEDNESDAY);

        $saturday = $this->givenADraw(self::SATURDAY);
        $wednesday = $this->givenADraw(self::WEDNESDAY);

        self::assertSame([$saturdays], $this->ticketsEvaluatedFor($saturday));
        self::assertSame($saturdays, $this->ticketShownFor($saturday));
        self::assertSame([$wednesdays], $this->ticketsEvaluatedFor($wednesday));
        self::assertSame($wednesdays, $this->ticketShownFor($wednesday));

        $this->projections()->rebuild('ticket_read_model');

        self::assertSame([$saturdays], $this->ticketsEvaluatedFor($saturday), 'after a rebuild');
        self::assertSame([$wednesdays], $this->ticketsEvaluatedFor($wednesday), 'after a rebuild');
    }

    /**
     * What is booked is a fact, and the page has to show the ticket it was
     * booked to. Working the ticket out afresh put a slip entered afterwards
     * under the amount another one had won.
     */
    public function testWinningsAreShownWithTheTicketTheyWereBookedTo(): void
    {
        $played = $this->givenATicket('2026-01-01', DrawSchedule::BOTH);
        $drawId = $this->givenADraw(self::WEDNESDAY);
        $this->recordDrawWinnings()->handle(new RecordDrawWinningsCommand($drawId, 100.00));

        $this->givenATicket('2026-01-05', DrawSchedule::BOTH);

        self::assertSame($played, $this->ticketShownFor($drawId));
    }

    /**
     * Tickets from before the Laufzeit was recorded carry no draw days. They
     * were billed by their period, so the period is what they go on playing.
     */
    public function testATicketWithoutRecordedDrawDaysPlaysItsWholePeriod(): void
    {
        $ticketId = $this->givenATicket('2026-01-01', DrawSchedule::BOTH);
        $this->db->execute('UPDATE ticket SET duration_weeks = NULL, draw_days = NULL');

        self::assertSame([$ticketId], $this->ticketsEvaluatedFor($this->givenADraw(self::WEDNESDAY)));
        self::assertSame([$ticketId], $this->ticketsEvaluatedFor($this->givenADraw(self::SATURDAY)));
    }

    /** @param DrawSchedule::* $drawDays */
    private function givenATicket(string $periodStart, string $drawDays): int
    {
        $ticket = $this->submitTicket()->handle(
            new SubmitTicketCommand($this->tippYearId, $periodStart, 4, $drawDays)
        );
        self::assertNotNull($ticket->resourceId);

        return $ticket->resourceId;
    }

    private function givenADraw(string $date): int
    {
        $draw = $this->recordDraw()->handle(
            new RecordDrawCommand($this->tippYearId, $date, [3, 12, 19, 27, 40, 41], 4)
        );
        self::assertNotNull($draw->resourceId);

        return $draw->resourceId;
    }

    /** @return list<int> the tickets whose rows were evaluated for the draw */
    private function ticketsEvaluatedFor(int $drawId): array
    {
        return array_map(
            static fn (array $row): int => Row::int($row, 'ticket_id'),
            $this->db->fetchAll(
                '
                SELECT DISTINCT tr.ticket_id
                FROM ticket_row_match m
                JOIN ticket_row tr ON tr.ticket_row_id = m.ticket_row_id
                WHERE m.draw_id = ?
                ',
                [$drawId]
            )
        );
    }

    /** The ticket B-05 lists underneath the draw. */
    private function ticketShownFor(int $drawId): ?int
    {
        $result = $this->getDraws()->handle(new GetDrawsQuery($this->tippYearId))->toArray();

        /** @var list<array{drawId: int, ticket: array{ticketId: int}|null}> $draws */
        $draws = $result['draws'];

        foreach ($draws as $draw) {
            if ($draw['drawId'] === $drawId) {
                return $draw['ticket']['ticketId'] ?? null;
            }
        }

        self::fail("Draw $drawId is not listed at all");
    }
}
