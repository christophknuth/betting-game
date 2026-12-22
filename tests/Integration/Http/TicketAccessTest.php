<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\AddMemberCommand;
use BettingGame\Application\Command\AssignBetRowCommand;
use BettingGame\Application\Command\CreateBetPeriodCommand;
use BettingGame\Application\Command\CreateTippYearCommand;
use BettingGame\Application\Command\SubmitTicketCommand;
use BettingGame\Presentation\Http\JsonResponse;

/**
 * B-30: what is on the ticket, before anything has been drawn.
 *
 * Until now the numbers appeared with the first draw - which is after the day
 * on which a mistake could still have been noticed.
 */
final class TicketAccessTest extends HttpTestCase
{
    private int $tippYearId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->givenParticipant(7, 'Berta');
        $this->givenParticipant(8, 'Anton');
        $this->givenParticipant(9, 'Clara');

        $this->tippYearId = $this->createTippYear()->handle(
            new CreateTippYearCommand('Tippjahr 2026', '2026-01-01', '2026-12-31', 1.20, 0.60, 1.00)
        )->resourceId ?? 0;
        $periodId = $this->createBetPeriod()->handle(
            new CreateBetPeriodCommand($this->tippYearId, '2026', '2026-01-01', '2026-12-31')
        )->resourceId ?? 0;

        foreach ([7 => [3, 12, 19, 27, 33, 45], 8 => [1, 2, 4, 5, 6, 7]] as $id => $numbers) {
            $this->addMember()->handle(new AddMemberCommand($this->tippYearId, $id));
            $this->assignBetRow()->handle(new AssignBetRowCommand($id, $periodId, $numbers));
        }

        $this->startTippYear($this->tippYearId);
        $this->submitTicket()->handle(new SubmitTicketCommand($this->tippYearId, '2026-01-01', 4, 'both'));
        $this->submitTicket()->handle(
            new SubmitTicketCommand($this->tippYearId, '2026-01-29', 1, 'saturday', null, '1234567')
        );
    }

    public function testAMemberSeesEveryTicketWithTheNumbersOnIt(): void
    {
        $response = $this->ticketsFor($this->token(7));

        self::assertSame(200, $response->statusCode());
        self::assertSame($this->tippYearId, $response->data()['tippYearId']);

        $tickets = $response->data()['tickets'];
        self::assertIsArray($tickets);
        self::assertCount(2, $tickets);

        self::assertIsArray($tickets[0]);
        self::assertSame('2026-01-29', $tickets[0]['periodStart'], 'the newest first');
        self::assertSame('2026-02-04', $tickets[0]['periodEnd']);
        self::assertSame(1, $tickets[0]['durationWeeks']);
        self::assertSame('saturday', $tickets[0]['drawDays']);
        self::assertSame(1, $tickets[0]['drawCount']);
        self::assertSame('1234567', $tickets[0]['lotteryReference']);
        self::assertSame(7, $tickets[0]['superzahl']);
        self::assertSame(3.0, $tickets[0]['totalCost']);
        self::assertSame('submitted', $tickets[0]['status']);

        self::assertIsArray($tickets[1]);
        self::assertNull($tickets[1]['superzahl'], 'missing, and that has to be visible');
        self::assertIsArray($tickets[1]['rows']);
        self::assertSame(['Anton', 'Berta'], array_column($tickets[1]['rows'], 'displayName'));
        self::assertSame(
            [[1, 2, 4, 5, 6, 7], [3, 12, 19, 27, 33, 45]],
            array_column($tickets[1]['rows'], 'numbers')
        );
    }

    /** The same rule as for the draws, for the same reason: it carries names. */
    public function testWhoDoesNotPlayTheYearIsRefused(): void
    {
        self::assertSame(403, $this->ticketsFor($this->token(9))->statusCode());
        self::assertSame(403, $this->ticketsFor($this->token(9), 999)->statusCode());
        self::assertSame(200, $this->ticketsFor($this->token(9, ['admin']))->statusCode());
        self::assertSame(404, $this->ticketsFor($this->token(9, ['admin']), 999)->statusCode());
    }

    public function testAMembershipThatHasEndedStillOpensItsYear(): void
    {
        $this->db->execute("UPDATE membership SET status = 'ended', left_at = NOW()");

        self::assertSame(200, $this->ticketsFor($this->token(7))->statusCode());
    }

    private function ticketsFor(string $token, ?int $tippYearId = null): JsonResponse
    {
        return $this->send('GET', '/tipp-years/' . ($tippYearId ?? $this->tippYearId) . '/tickets', $token);
    }
}
