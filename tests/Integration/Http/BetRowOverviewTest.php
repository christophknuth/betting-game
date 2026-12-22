<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\AssignBetRowCommand;
use BettingGame\Application\Command\CreateBetPeriodCommand;
use BettingGame\Application\Command\CreateTippYearCommand;
use BettingGame\Presentation\Http\JsonResponse;

/** B-06: who already has a row for a period, before a second one is entered. */
final class BetRowOverviewTest extends HttpTestCase
{
    private int $first;
    private int $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->givenParticipant(7, 'Berta');
        $this->givenParticipant(8, 'Anton');

        $year = $this->createTippYear()->handle(
            new CreateTippYearCommand('Tippjahr 2026', '2026-01-01', '2026-12-31', 1.20)
        )->resourceId ?? 0;
        $this->first = $this->createBetPeriod()->handle(
            new CreateBetPeriodCommand($year, 'Q1', '2026-01-01', '2026-03-31')
        )->resourceId ?? 0;
        $this->second = $this->createBetPeriod()->handle(
            new CreateBetPeriodCommand($year, 'Q2', '2026-04-01', '2026-06-30')
        )->resourceId ?? 0;

        $this->assignBetRow()->handle(new AssignBetRowCommand(7, $this->first, [3, 12, 19, 27, 33, 45]));
        $this->assignBetRow()->handle(new AssignBetRowCommand(8, $this->first, [1, 2, 4, 5, 6, 7]));
        $this->assignBetRow()->handle(new AssignBetRowCommand(7, $this->second, [8, 9, 10, 11, 13, 14]));
    }

    public function testTheRowsOfAPeriodComeWithTheirNumbersAndNames(): void
    {
        $response = $this->rowsOf($this->first, $this->token(1, ['admin']));

        self::assertSame(200, $response->statusCode());
        self::assertSame($this->first, $response->data()['betPeriodId']);

        $rows = $response->data()['betRows'];
        self::assertIsArray($rows);
        self::assertSame(['Anton', 'Berta'], array_column($rows, 'displayName'));
        self::assertSame([8, 7], array_column($rows, 'participantId'));
        self::assertSame([[1, 2, 4, 5, 6, 7], [3, 12, 19, 27, 33, 45]], array_column($rows, 'numbers'));
    }

    public function testAnotherPeriodHasRowsOfItsOwn(): void
    {
        $rows = $this->rowsOf($this->second, $this->token(1, ['admin']))->data()['betRows'];

        self::assertIsArray($rows);
        self::assertSame([[8, 9, 10, 11, 13, 14]], array_column($rows, 'numbers'));
    }

    public function testAnUnknownPeriodIs404(): void
    {
        self::assertSame(404, $this->rowsOf(999, $this->token(1, ['admin']))->statusCode());
    }

    public function testOnlyAnAdministratorSeesThem(): void
    {
        self::assertSame(403, $this->rowsOf($this->first, $this->token(7))->statusCode());
    }

    private function rowsOf(int $betPeriodId, string $token): JsonResponse
    {
        return $this->send('GET', "/admin/bet-periods/$betPeriodId/bet-rows", $token);
    }
}
