<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\TurnOfYearHandler;
use BettingGame\Domain\Exception\ConcurrencyException;
use BettingGame\Presentation\Console\TurnOfYearRun;
use BettingGame\Presentation\Http\ErrorMapper;
use BettingGame\Presentation\Http\JsonResponse;
use BettingGame\Support\Row;
use DateTimeImmutable;
use Monolog\Logger;

/**
 * B-19 and B-20: which tipp year comes next, and the change to it.
 *
 * The syndicate's year begins in December. `$old` runs until 30 November 2025,
 * `$next` begins the day after.
 */
final class TurnOfYearTest extends HttpTestCase
{
    private const LAST_DAY = '2025-11-30';
    private const DAY_AFTER = '2025-12-01';

    private string $admin;
    private int $old;
    private int $next;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->token(1, ['admin'], 'kassenwart');
        $this->old = $this->givenAYear('2024/25', '2024-12-01', self::LAST_DAY);
        $this->next = $this->givenAYear('2025/26', self::DAY_AFTER, '2026-11-30');
        $this->setStatus($this->old, 'running');
    }

    // --- B-19: the successor ---

    public function testAYearIsGivenASuccessor(): void
    {
        self::assertNull($this->year($this->old)['successorId']);

        $this->accepted($this->assign($this->old, $this->next));

        self::assertSame($this->next, $this->year($this->old)['successorId']);
        self::assertSame('planned', $this->statusOf($this->next), 'nothing starts by that');
    }

    public function testTheSuccessorCanBeReplacedAndRemoved(): void
    {
        $later = $this->givenAYear('2026/27', '2026-12-01', '2027-11-30');
        $this->accepted($this->assign($this->old, $this->next));

        $this->accepted($this->assign($this->old, $later));
        self::assertSame($later, $this->year($this->old)['successorId']);

        $this->accepted($this->assign($this->old, null));
        self::assertNull($this->year($this->old)['successorId']);
        self::assertSame(
            [[null, $this->next], [$this->next, $later], [$later, null]],
            array_map(
                static fn (array $e): array => [$e['previous_successor_id'], $e['successor_id']],
                $this->events('tipp_year.successor_assigned')
            )
        );
    }

    public function testAYearDoesNotFollowItself(): void
    {
        $this->assertRefused('A tipp year cannot follow itself', $this->assign($this->old, $this->old));
    }

    public function testTheSuccessorHasToBePlanned(): void
    {
        $this->setStatus($this->next, 'closed');

        $this->assertRefused(
            'Only a planned tipp year can follow another one, this one is closed',
            $this->assign($this->old, $this->next)
        );
    }

    public function testTheSuccessorHasToBeginAfterTheYearEnds(): void
    {
        $earlier = $this->givenAYear('2023/24', '2023-12-01', '2024-11-30');

        $this->assertRefused(
            'The successor has to begin after 2025-11-30, it begins on 2023-12-01',
            $this->assign($this->old, $earlier)
        );
    }

    /** The key decides, not a check: two requests at once both pass a check. */
    public function testAYearFollowsAtMostOneOther(): void
    {
        $before = $this->givenAYear('2023/24', '2023-12-01', '2024-11-30');
        $this->accepted($this->assign($this->old, $this->next));

        $this->assertRefused('This tipp year already follows another one', $this->assign($before, $this->next));
        self::assertNull($this->year($before)['successorId']);
    }

    public function testNothingChangesOnceTheChangeHasHappened(): void
    {
        $later = $this->givenAYear('2026/27', '2026-12-01', '2027-11-30');
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));
        $this->turn(self::DAY_AFTER);

        foreach ([$later, null] as $successor) {
            $this->assertRefused(
                'The change to 2025/26 has already happened',
                $this->assign($this->old, $successor)
            );
        }
    }

    public function testAssigningWhatIsAlreadyThereIsRefused(): void
    {
        $this->assertRefused('This tipp year has no successor', $this->assign($this->old, null));

        $this->accepted($this->assign($this->old, $this->next));
        $this->assertRefused('2025/26 already is the successor', $this->assign($this->old, $this->next));
    }

    public function testAnUnknownYearIs404AndAMissingFieldIs400(): void
    {
        self::assertSame(404, $this->assign($this->old, 999)->statusCode());
        self::assertSame(404, $this->assign(999, $this->next)->statusCode());

        // null removes the successor, so leaving it out must not mean the same
        $this->accepted($this->assign($this->old, $this->next));
        self::assertSame(
            400,
            $this->put("/admin/tipp-years/{$this->old}/successor", ['other' => 1])->statusCode()
        );
        self::assertSame($this->next, $this->year($this->old)['successorId']);
    }

    public function testOnlyAnAdministratorAssignsIt(): void
    {
        self::assertSame(403, $this->send(
            'PUT',
            "/admin/tipp-years/{$this->old}/successor",
            $this->token(7),
            ['successorId' => $this->next]
        )->statusCode());
    }

    public function testOtherChangesLeaveTheSuccessorAlone(): void
    {
        $this->accepted($this->assign($this->old, $this->next));

        $this->setStatus($this->old, 'closed');

        self::assertSame($this->next, $this->year($this->old)['successorId']);
    }

    public function testARebuildKeepsTheSuccessor(): void
    {
        $this->accepted($this->assign($this->old, $this->next));
        $before = $this->db->fetchAll('SELECT * FROM tipp_year ORDER BY 1');

        $this->projections()->rebuild('tipp_year_read_model');

        self::assertSame($before, $this->db->fetchAll('SELECT * FROM tipp_year ORDER BY 1'));
        self::assertSame($this->next, $this->year($this->old)['successorId']);
    }

    // --- B-20: the change itself ---

    public function testTheDayAfterItsEndTheYearIsClosedAndTheSuccessorStarts(): void
    {
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));

        $this->turn(self::LAST_DAY);
        self::assertSame('running', $this->statusOf($this->old), 'its last day still belongs to it');

        $this->turn(self::DAY_AFTER);
        self::assertSame('closed', $this->statusOf($this->old));
        self::assertSame('running', $this->statusOf($this->next));
    }

    /** Whoever was away for a week finds the change made all the same. */
    public function testALateRunCatchesUp(): void
    {
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));

        $this->turn('2025-12-09');

        self::assertSame(['closed', 'running'], [$this->statusOf($this->old), $this->statusOf($this->next)]);
    }

    /** The containers run on UTC, where the old day has another hour to go. */
    public function testTheYearEndsAtMidnightInGermany(): void
    {
        $this->turn('2025-11-30T22:59:00+00:00');
        self::assertSame('running', $this->statusOf($this->old));

        $this->turn('2025-11-30T23:05:00+00:00');
        self::assertSame('closed', $this->statusOf($this->old));
    }

    /** It is not for a machine to share out money (B-13). */
    public function testItDoesNotDistributeAnything(): void
    {
        $this->turn(self::DAY_AFTER);

        self::assertSame('closed', $this->statusOf($this->old));
        self::assertSame([], $this->db->fetchAll('SELECT * FROM payout'));
    }

    /** Then nothing runs, which gets noticed - unlike a year quietly going on. */
    public function testWithoutASuccessorTheYearIsOnlyClosed(): void
    {
        $this->givenABetPeriod($this->next);

        $this->turn(self::DAY_AFTER);

        self::assertSame(['closed', 'planned'], [$this->statusOf($this->old), $this->statusOf($this->next)]);
    }

    /**
     * It would accept tickets, and no row would be valid on any of them. The
     * old year ends regardless - it is over - and the new one starts with the
     * first run after somebody has added the periods.
     */
    public function testASuccessorWithoutBetPeriodsWaitsForThem(): void
    {
        $this->accepted($this->assign($this->old, $this->next));

        $this->turn(self::DAY_AFTER);
        self::assertSame(['closed', 'planned'], [$this->statusOf($this->old), $this->statusOf($this->next)]);
        self::assertTrue(
            $this->logRecords->hasWarningThatContains('has no bet periods'),
            'somebody has to hear about it'
        );

        $this->turn('2025-12-02');
        self::assertSame('planned', $this->statusOf($this->next));

        $this->givenABetPeriod($this->next);
        $this->turn('2025-12-03');
        self::assertSame('running', $this->statusOf($this->next));
    }

    public function testASuccessorAssignedAfterwardsStartsWithTheNextRun(): void
    {
        $this->givenABetPeriod($this->next);
        $this->turn(self::DAY_AFTER);

        $this->accepted($this->assign($this->old, $this->next));
        $this->turn(self::DAY_AFTER);

        self::assertSame('running', $this->statusOf($this->next));
    }

    /** Closing a year early does not make it over. */
    public function testAYearClosedEarlyDoesNotStartItsSuccessorBeforeItsEnd(): void
    {
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));
        $this->setStatus($this->old, 'closed');

        $this->turn('2025-10-15');
        self::assertSame('planned', $this->statusOf($this->next));

        $this->turn(self::DAY_AFTER);
        self::assertSame('running', $this->statusOf($this->next));
    }

    /** Another year running is the administrator's doing, and stays. */
    public function testARunningYearIsNotPushedAside(): void
    {
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));
        $this->setStatus($this->old, 'closed');
        $other = $this->givenAYear('Zwischenjahr', '2027-01-01', '2027-06-30');
        $this->setStatus($other, 'running');

        $this->turn(self::DAY_AFTER);

        self::assertSame(['running', 'planned'], [$this->statusOf($other), $this->statusOf($this->next)]);
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));
        $this->turn(self::DAY_AFTER);
        $before = $this->footprint();

        self::assertSame('Nothing to do', $this->turn(self::DAY_AFTER));

        self::assertSame($before, $this->footprint(), 'no event and no line in the command history either');
    }

    /** Both saw the year still running. The one that comes second must not count. */
    public function testOfTwoRunsAtTheSameTimeOneMakesTheChange(): void
    {
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));
        $handler = $this->turnOfYear();
        $first = $handler->due(new DateTimeImmutable(self::DAY_AFTER));
        $second = $handler->due(new DateTimeImmutable(self::DAY_AFTER));

        $handler->handle($first);
        $before = $this->footprint();

        try {
            $handler->handle($second);
            self::fail('The change was made twice');
        } catch (ConcurrencyException) {
            self::assertSame($before, $this->footprint());
        }
    }

    /** Neither half without the other: a closed year and nothing running helps nobody. */
    public function testTheChangeIsMadeAsAWholeOrNotAtAll(): void
    {
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));
        $handler = $this->turnOfYear();
        $turn = $handler->due(new DateTimeImmutable(self::DAY_AFTER));
        // Somebody changes the new year between the look and the change
        $this->setStatus($this->next, 'closed');

        try {
            $handler->handle($turn);
            self::fail('Started a year that is not planned any more');
        } catch (ConcurrencyException) {
            self::assertSame('running', $this->statusOf($this->old));
        }
    }

    /** An automation did it and not an administrator, and that stays visible. */
    public function testTheHistoryNamesTheRunAndNotAPerson(): void
    {
        $this->givenABetPeriod($this->next);
        $this->accepted($this->assign($this->old, $this->next));
        $this->turn(self::DAY_AFTER);

        $command = $this->db->fetchOne("SELECT * FROM command_log WHERE command_type = 'TurnOfYear'");
        self::assertNotNull($command);
        self::assertSame(TurnOfYearRun::ISSUER, $command['issued_by']);
        self::assertSame('completed', $command['status']);
        self::assertSame($this->old, $command['resource_id']);

        foreach ([$this->old => 'closed', $this->next => 'running'] as $yearId => $status) {
            $events = $this->send('GET', "/admin/audit/tipp_year/$yearId", $this->admin)->data()['events'];
            self::assertIsArray($events);
            $last = $events[array_key_last($events)];
            self::assertIsArray($last);
            self::assertSame('tipp_year.status_changed', $last['eventType']);
            self::assertIsArray($last['data']);
            self::assertSame($status, $last['data']['to_status']);
            self::assertSame($command['command_id'], $last['causationId']);
            self::assertSame(TurnOfYearRun::ISSUER, $last['issuedBy']);
        }
    }

    // --- Helpers ---

    private function turnOfYear(): TurnOfYearHandler
    {
        return new TurnOfYearHandler($this->tippYears, $this->betPeriods, $this->transaction);
    }

    private function turn(string $now): string
    {
        return (new TurnOfYearRun(
            $this->turnOfYear(),
            $this->commandLog,
            $this->commandContext,
            new ErrorMapper(true),
            new Logger('test', [$this->logRecords])
        ))->run(new DateTimeImmutable($now));
    }

    private function givenAYear(string $name, string $start, string $end): int
    {
        return $this->accepted($this->send('POST', '/admin/tipp-years', $this->admin, [
            'name' => $name,
            'startDate' => $start,
            'endDate' => $end,
            'ticketCostPerRow' => 1.20,
        ]));
    }

    private function givenABetPeriod(int $yearId): void
    {
        $year = $this->year($yearId);
        $this->accepted($this->send('POST', "/admin/tipp-years/$yearId/bet-periods", $this->admin, [
            'name' => 'Ganzes Jahr',
            'startDate' => $year['startDate'],
            'endDate' => $year['endDate'],
        ]));
    }

    private function setStatus(int $yearId, string $status): void
    {
        $this->accepted($this->put("/admin/tipp-years/$yearId/status", ['status' => $status]));
    }

    private function assign(int $yearId, ?int $successorId): JsonResponse
    {
        return $this->put("/admin/tipp-years/$yearId/successor", ['successorId' => $successorId]);
    }

    /** @param array<string, mixed> $body */
    private function put(string $uri, array $body): JsonResponse
    {
        return $this->send('PUT', $uri, $this->admin, $body);
    }

    private function accepted(JsonResponse $response): int
    {
        self::assertSame(202, $response->statusCode(), json_encode($response->data(), JSON_THROW_ON_ERROR));
        $id = $response->data()['resourceId'];
        self::assertIsInt($id);

        return $id;
    }

    private function assertRefused(string $message, JsonResponse $response): void
    {
        self::assertSame(409, $response->statusCode(), json_encode($response->data(), JSON_THROW_ON_ERROR));
        self::assertSame($message, $response->data()['message']);
    }

    /** @return array<string, mixed> the year as the list shows it */
    private function year(int $id): array
    {
        /** @var list<array<string, mixed>> $years */
        $years = $this->send('GET', '/admin/tipp-years', $this->admin)->data()['tippYears'];

        foreach ($years as $year) {
            if ($year['tippYearId'] === $id) {
                return $year;
            }
        }

        self::fail("Tipp year $id is not in the list");
    }

    private function statusOf(int $yearId): ?string
    {
        return $this->tippYears->find($yearId)?->status()->value();
    }

    /** @return array<string, mixed>|null */
    private function footprint(): ?array
    {
        return $this->db->fetchOne(
            'SELECT (SELECT COUNT(*) FROM event_store) AS events, (SELECT COUNT(*) FROM command_log) AS commands,
                    (SELECT GROUP_CONCAT(status ORDER BY tipp_year_id) FROM tipp_year) AS statuses'
        );
    }

    /** @return list<array<string, mixed>> the payloads of one kind of event, in order */
    private function events(string $type): array
    {
        return array_map(
            static fn (array $row): array => Row::json($row, 'event_data'),
            $this->db->fetchAll(
                'SELECT event_data FROM event_store WHERE event_type = ? ORDER BY event_store_id',
                [$type]
            )
        );
    }
}
