<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\TurnOfYearHandler;
use BettingGame\Application\Import\ImportSchedule;
use BettingGame\Application\Import\LotteryResults;
use BettingGame\Application\Import\LotteryResultsException;
use BettingGame\Application\Import\PublishedDraw;
use BettingGame\Application\Import\PublishedQuotes;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Domain\ValueObject\EmailAddress;
use BettingGame\Domain\ValueObject\LottoNumbers;
use BettingGame\Domain\ValueObject\Superzahl;
use BettingGame\Infrastructure\Projection\TippYearProjector;
use BettingGame\Presentation\Console\ClockRun;
use BettingGame\Presentation\Console\DrawImportRun;
use BettingGame\Presentation\Console\TurnOfYearRun;
use BettingGame\Presentation\Http\ErrorMapper;
use BettingGame\Presentation\Http\JsonResponse;
use DateTimeImmutable;
use Monolog\Logger;
use RuntimeException;

/**
 * B-32: numbers and quotes are fetched, the quotes wait for a confirmation.
 *
 * Wednesday, 23 December 2026: 8 16 33 36 37 45, Superzahl 5. Anna's row has
 * three of them and the ticket the Superzahl, which is class 7.
 */
final class DrawImportTest extends HttpTestCase
{
    private const DRAW = '2026-12-23';
    private const EVENING = '2026-12-23 20:30 Europe/Berlin';
    private const NOON_AFTER = '2026-12-24 12:00 Europe/Berlin';

    private const QUOTES = [1 => 0.0, 559112.3, 15506.0, 4585.3, 198.2, 50.7, 20.7, 10.9, 6.0];

    private string $admin;
    private int $year;

    /** @var LotteryResults&object{asked: list<string>, drawDate: string, quotesDate: string, down: bool} */
    private LotteryResults $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->token(1, ['admin'], 'kassenwart');
        $this->source = $this->source();
        $this->givenParticipant(7, 'Anna');

        $this->year = $this->accepted($this->send('POST', '/admin/tipp-years', $this->admin, [
            'name' => '2026/27',
            'startDate' => '2026-12-01',
            'endDate' => '2027-11-30',
            'ticketCostPerRow' => 1.20,
        ]));
        $period = $this->accepted($this->send('POST', "/admin/tipp-years/{$this->year}/bet-periods", $this->admin, [
            'name' => 'Ganzes Jahr',
            'startDate' => '2026-12-01',
            'endDate' => '2027-11-30',
        ]));
        $this->accepted($this->send('POST', "/admin/tipp-years/{$this->year}/members", $this->admin, [
            'participantId' => 7,
        ]));
        $this->accepted($this->send('PUT', '/admin/participants/7/bet-row', $this->admin, [
            'betPeriodId' => $period,
            'numbers' => [1, 2, 3, 8, 16, 33],
        ]));
        $this->startTippYear($this->year);
        $this->accepted($this->send('POST', "/admin/tipp-years/{$this->year}/tickets", $this->admin, [
            'periodStart' => '2026-12-02',
            'durationWeeks' => 4,
            'drawDays' => 'both',
            'superzahl' => 5,
        ]));

        // B-34: as the request would. The fee is no concern of the runs below.
        $this->kernel->terminate();
    }

    // --- The numbers ---

    public function testTheNumbersAreRecordedAndTheRowsEvaluated(): void
    {
        $this->givenAskedUpTo('2026-12-19');

        self::assertSame(['Imported the numbers of 2026-12-23'], $this->import(self::EVENING));

        $draw = $this->draw();
        self::assertSame([8, 16, 33, 36, 37, 45], $draw['numbers']);
        self::assertSame(5, $draw['superzahl']);
        self::assertSame('drawn', $draw['status']);
        self::assertIsArray($draw['ticket']);
        self::assertSame(
            [['winningClass' => 7, 'rowCount' => 1, 'amount' => 0.0]],
            $draw['ticket']['winningClasses']
        );
    }

    public function testTheHistoryNamesTheImportAndNoAdministrator(): void
    {
        $this->import(self::EVENING);

        self::assertSame(
            [['command_type' => 'ImportDraw', 'issued_by' => 'system:draw-import', 'status' => 'completed']],
            $this->db->fetchAll(
                "SELECT command_type, issued_by, status FROM command_log WHERE command_type = 'ImportDraw'"
            )
        );

        $id = $this->draw()['drawId'];
        self::assertIsInt($id);
        $trail = json_encode(
            $this->send('GET', "/admin/audit/draw/$id", $this->admin)->data(),
            JSON_THROW_ON_ERROR
        );
        self::assertStringContainsString('system:draw-import', $trail);
    }

    public function testNothingIsAskedBeforeHalfPastEight(): void
    {
        $this->givenAskedUpTo('2026-12-19');

        self::assertSame([], $this->import('2026-12-23 20:29 Europe/Berlin'));
        self::assertSame([], $this->source->asked);
    }

    public function testEachDrawIsAskedAboutOnce(): void
    {
        $this->givenAskedUpTo('2026-12-19');

        $this->import(self::EVENING);
        $this->import('2026-12-23 20:31 Europe/Berlin');
        $this->import('2026-12-24 08:00 Europe/Berlin');

        self::assertSame(['numbers'], $this->source->asked);
    }

    public function testADrawThatIsNotPublishedYetIsNotRecordedAndNotAskedForAgain(): void
    {
        $this->givenAskedUpTo('2026-12-19');
        $this->source->drawDate = '2026-12-19';

        self::assertSame(
            ['The numbers of 2026-12-23 could not be imported: Not published yet, the last ones are of 2026-12-19'],
            $this->import(self::EVENING)
        );
        self::assertSame([], $this->import('2026-12-23 20:31 Europe/Berlin'));

        self::assertSame(['numbers'], $this->source->asked);
        self::assertSame([], $this->draws->findByTippYear($this->year));
        self::assertTrue($this->logRecords->hasErrorThatContains('have to be entered by hand'));
    }

    public function testASourceThatIsDownIsLoggedAndTheDrawCanBeEnteredByHand(): void
    {
        $this->source->down = true;
        $this->import(self::EVENING);

        self::assertTrue($this->logRecords->hasErrorThatContains('have to be entered by hand'));
        $this->accepted($this->recordByHand([1, 2, 3, 4, 5, 6]));
    }

    public function testWhatSomebodyHasEnteredIsNotAskedAbout(): void
    {
        $this->givenAskedUpTo('2026-12-19');
        $this->accepted($this->recordByHand([1, 2, 3, 4, 5, 6]));

        self::assertSame([], $this->import(self::EVENING));
        self::assertSame([], $this->source->asked);
        self::assertSame([1, 2, 3, 4, 5, 6], $this->draw()['numbers']);
    }

    public function testADrawOutsideEveryTippYearIsNotAskedAbout(): void
    {
        self::assertSame([], $this->import('2028-01-06 12:00 Europe/Berlin'));
        self::assertSame([], $this->source->asked);
    }

    // --- The quotes ---

    public function testTheQuotesAreStoredAndNothingIsBooked(): void
    {
        $this->import(self::EVENING);

        self::assertSame(['Imported the quotes of 2026-12-23'], $this->import(self::NOON_AFTER));

        $draw = $this->draw();
        self::assertSame('drawn', $draw['status']);
        self::assertIsArray($draw['ticket']);
        self::assertNull($draw['ticket']['totalAmount']);
        self::assertSame(0.0, $this->draws->totalWinnings($this->year));
        self::assertSame(20.7, $this->quoteOf(7));
    }

    public function testTheAdministratorsConfirmationBooksThem(): void
    {
        $this->import(self::EVENING);
        $this->import(self::NOON_AFTER);
        $id = $this->draw()['drawId'];
        self::assertIsInt($id);

        $this->accepted($this->send('PUT', "/admin/draws/$id/winnings", $this->admin, [
            'winningClasses' => [['winningClass' => 7, 'amountPerRow' => $this->quoteOf(7)]],
        ]));

        self::assertSame('evaluated', $this->draw()['status']);
        self::assertSame(20.7, $this->draws->totalWinnings($this->year));
        self::assertSame(
            ['kassenwart'],
            array_column($this->db->fetchAll(
                "SELECT issued_by FROM command_log WHERE command_type LIKE '%recordWinnings%'"
            ), 'issued_by')
        );
    }

    public function testQuotesAreAskedForOnceAndNotBeforeNoon(): void
    {
        $this->import(self::EVENING);
        $this->source->asked = [];

        $this->import('2026-12-24 11:59 Europe/Berlin');
        self::assertSame([], $this->source->asked);

        $this->import(self::NOON_AFTER);
        $this->import('2026-12-24 12:01 Europe/Berlin');
        self::assertSame(['quotes'], $this->source->asked);
    }

    public function testQuotesOfTheDrawBeforeAreNotTakenForThisOne(): void
    {
        $this->import(self::EVENING);
        $this->source->quotesDate = '2026-12-19';

        $this->import(self::NOON_AFTER);

        self::assertSame([], $this->quotes());
    }

    /** The numbers failed: they are typed in, and the quotes are there already. */
    public function testQuotesAreKeptForADrawThatIsStillMissing(): void
    {
        $this->source->drawDate = '2026-12-19';
        $this->import(self::EVENING);
        $this->import(self::NOON_AFTER);

        self::assertSame(20.7, $this->quoteOf(7));
    }

    public function testADrawThatIsBookedNeedsNoQuotes(): void
    {
        $id = $this->accepted($this->recordByHand([1, 2, 3, 4, 5, 6]));
        $this->accepted($this->send('PUT', "/admin/draws/$id/winnings", $this->admin, ['totalAmount' => 12.0]));

        self::assertSame([], $this->import(self::NOON_AFTER));
        self::assertSame([], $this->source->asked);
    }

    public function testARebuildLeavesTheQuotesAlone(): void
    {
        $this->import(self::EVENING);
        $this->import(self::NOON_AFTER);
        $before = $this->quotes();

        // From the tipp year on and not everything: Anna was written by hand
        $this->projections()->rebuild(TippYearProjector::NAME);

        self::assertSame($before, $this->quotes());
        self::assertSame('drawn', $this->draw()['status']);
    }

    public function testOnlyAnAdministratorReadsTheQuotes(): void
    {
        $uri = "/admin/tipp-years/{$this->year}/draw-quotes";

        self::assertSame(403, $this->send('GET', $uri, $this->token(7))->statusCode());
        self::assertSame(401, $this->send('GET', $uri)->statusCode());
        self::assertSame(200, $this->send('GET', $uri, $this->admin)->statusCode());
        self::assertSame(404, $this->send('GET', '/admin/tipp-years/999/draw-quotes', $this->admin)->statusCode());
    }

    // --- Together with the turn of the year, as the clock runs it ---

    public function testTheClockDoesBoth(): void
    {
        $this->givenAskedUpTo('2026-12-19');

        self::assertSame(
            ['Nothing to do', 'Imported the numbers of 2026-12-23'],
            $this->clock($this->tippYears, $this->importRun())
        );
    }

    public function testTheClockAsksNobodyWhileTheImportIsSwitchedOff(): void
    {
        self::assertSame(['Nothing to do'], $this->clock($this->tippYears, null));
        self::assertSame([], $this->source->asked);
    }

    /** A draw is published once, and nobody can fetch it after the next one. */
    public function testADrawIsFetchedEvenIfTheTurnOfTheYearFails(): void
    {
        $this->givenAskedUpTo('2026-12-19');
        $broken = self::createStub(TippYearRepositoryInterface::class);
        $broken->method('findRunning')->willThrowException(new RuntimeException('Broken'));

        try {
            $this->clock($broken, $this->importRun());
            self::fail('The failure has to reach the service, or it does not try again');
        } catch (RuntimeException $e) {
            self::assertSame('Broken', $e->getMessage());
        }

        self::assertSame([8, 16, 33, 36, 37, 45], $this->draw()['numbers']);
    }

    /** B-34: nor does that keep the mails that are still waiting. */
    public function testAMailThatDidNotGetThroughIsSentEvenIfTheTurnOfTheYearFails(): void
    {
        $this->givenParticipant(8, 'Bernd');
        $this->contacts->saveEmail(8, new EmailAddress('bernd@example.org'));
        $this->notificationQueue->registrationApproved(8);
        $broken = self::createStub(TippYearRepositoryInterface::class);
        $broken->method('findRunning')->willThrowException(new RuntimeException('Broken'));

        try {
            $this->clock($broken, null);
            self::fail('The failure has to reach the service, or it does not try again');
        } catch (RuntimeException $e) {
            self::assertSame('Broken', $e->getMessage());
        }

        self::assertSame(['bernd@example.org'], $this->mailer->recipients());
        self::assertSame(['Nothing to do'], $this->clock($this->tippYears, null), 'and only once');
    }

    // --- Helpers ---

    /** @return list<string> */
    private function import(string $now): array
    {
        return $this->importRun()->run(new DateTimeImmutable($now));
    }

    /** @return list<string> what it said, on the evening of the draw */
    private function clock(TippYearRepositoryInterface $tippYears, ?DrawImportRun $imports): array
    {
        $said = [];

        (new ClockRun(
            new TurnOfYearRun(
                new TurnOfYearHandler($tippYears, $this->betPeriods, $this->transaction),
                $this->commandLog,
                $this->commandContext,
                new ErrorMapper(true),
                new Logger('test', [$this->logRecords])
            ),
            $imports,
            $this->sendNotifications(new Logger('test', [$this->logRecords]))
        ))->run(new DateTimeImmutable(self::EVENING), static function (string $message) use (&$said): void {
            $said[] = $message;
        });

        return $said;
    }

    private function importRun(): DrawImportRun
    {
        return new DrawImportRun(
            new ImportSchedule(),
            $this->source,
            $this->drawImports,
            $this->draws,
            $this->tippYears,
            $this->recordDraw(),
            $this->commandLog,
            $this->commandContext,
            new ErrorMapper(true),
            new Logger('test', [$this->logRecords])
        );
    }

    /** As if the import had been running since before that draw. */
    private function givenAskedUpTo(string $drawDate): void
    {
        foreach (['numbers', 'quotes'] as $kind) {
            self::assertTrue($this->drawImports->claim($kind, new DateTimeImmutable($drawDate)));
        }
    }

    /** @param list<int> $numbers */
    private function recordByHand(array $numbers): JsonResponse
    {
        return $this->send('POST', '/admin/draws', $this->admin, [
            'tippYearId' => $this->year,
            'drawDate' => self::DRAW,
            'numbers' => $numbers,
            'superzahl' => 0,
        ]);
    }

    /** @return array<string, mixed> the one draw of the year, as a member sees it */
    private function draw(): array
    {
        /** @var list<array<string, mixed>> $draws */
        $draws = $this->send('GET', "/tipp-years/{$this->year}/draws", $this->token(7))->data()['draws'];
        self::assertCount(1, $draws);

        return $draws[0];
    }

    /** @return list<array<string, mixed>> */
    private function quotes(): array
    {
        /** @var list<array<string, mixed>> $quotes */
        $quotes = $this->send(
            'GET',
            "/admin/tipp-years/{$this->year}/draw-quotes",
            $this->admin
        )->data()['quotes'];

        return $quotes;
    }

    private function quoteOf(int $winningClass): ?float
    {
        $quotes = $this->quotes();
        self::assertCount(1, $quotes);
        self::assertSame(self::DRAW, $quotes[0]['drawDate']);

        /** @var list<array{winningClass: int, amountPerRow: float}> $classes */
        $classes = $quotes[0]['winningClasses'];
        self::assertCount(9, $classes);

        return array_column($classes, 'amountPerRow', 'winningClass')[$winningClass];
    }

    private function accepted(JsonResponse $response): int
    {
        self::assertSame(202, $response->statusCode(), json_encode($response->data(), JSON_THROW_ON_ERROR));
        $id = $response->data()['resourceId'];
        self::assertIsInt($id);

        return $id;
    }

    /** @return LotteryResults&object{asked: list<string>, drawDate: string, quotesDate: string, down: bool} */
    private function source(): LotteryResults
    {
        return new class (self::DRAW, self::QUOTES) implements LotteryResults {
            /** @var list<string> */
            public array $asked = [];
            public string $drawDate;
            public string $quotesDate;
            public bool $down = false;

            /** @param array<int, float> $quotes */
            public function __construct(string $date, private array $quotes)
            {
                $this->drawDate = $date;
                $this->quotesDate = $date;
            }

            public function lastDraw(): PublishedDraw
            {
                $this->ask('numbers');

                return new PublishedDraw(
                    new DateTimeImmutable($this->drawDate),
                    new LottoNumbers([37, 45, 33, 8, 16, 36]),
                    new Superzahl(5)
                );
            }

            public function lastQuotes(): PublishedQuotes
            {
                $this->ask('quotes');

                return new PublishedQuotes(new DateTimeImmutable($this->quotesDate), $this->quotes);
            }

            private function ask(string $what): void
            {
                $this->asked[] = $what;

                if ($this->down) {
                    throw new LotteryResultsException('No answer');
                }
            }
        };
    }
}
