<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Application;

use BettingGame\Application\Command\AddMemberCommand;
use BettingGame\Application\Command\AssignBetRowCommand;
use BettingGame\Application\Command\BookDrawWinnings;
use BettingGame\Application\Command\CorrectDrawCommand;
use BettingGame\Application\Command\CorrectDrawHandler;
use BettingGame\Application\Command\CreateBetPeriodCommand;
use BettingGame\Application\Command\CreateTippYearCommand;
use BettingGame\Application\Command\DistributePayoutCommand;
use BettingGame\Application\Command\DistributePayoutHandler;
use BettingGame\Application\Command\EvaluateDrawRows;
use BettingGame\Application\Command\RecordDrawCommand;
use BettingGame\Application\Command\RecordDrawHandler;
use BettingGame\Application\Command\RecordDrawWinningsCommand;
use BettingGame\Application\Command\RecordDrawWinningsHandler;
use BettingGame\Application\Command\SettleOpenFees;
use BettingGame\Application\Command\SubmitTicketCommand;
use BettingGame\Application\Command\SubmitTicketHandler;
use BettingGame\Domain\Model\Draw;
use BettingGame\Domain\Model\Fee;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\FeeRepositoryInterface;
use BettingGame\Domain\ValueObject\DrawSchedule;
use DateTimeImmutable;
use RuntimeException;

/**
 * A command that fails halfway leaves nothing behind.
 *
 * Each repository commits its own aggregate, which is atomic for one of them
 * and says nothing about a command that writes several. The ticket was the
 * expensive case: it stayed, some of its fees did not, and handing it in again
 * was refused because its period was taken.
 *
 * The failure is injected by a stub that passes everything through to the real
 * repository up to the write that is meant to break. What is asserted is the
 * database, not the stub.
 */
final class AtomicCommandTest extends ApplicationTestCase
{
    private const TABLES = [
        'event_store', 'event_stream', 'ticket', 'ticket_row', 'fee',
        'draw', 'ticket_draw_result', 'ticket_row_match', 'tipp_year', 'payout', 'payout_share',
        'notification',
    ];

    private int $tippYearId;

    protected function setUp(): void
    {
        parent::setUp();

        $year = $this->createTippYear()->handle(
            new CreateTippYearCommand('Tippjahr 2026', '2026-01-01', '2026-12-31', 1.20)
        );
        self::assertNotNull($year->resourceId);
        $this->tippYearId = $year->resourceId;

        $period = $this->createBetPeriod()->handle(
            new CreateBetPeriodCommand($this->tippYearId, '2026', '2026-01-01', '2026-12-31')
        );
        self::assertNotNull($period->resourceId);

        foreach ([7 => 'Anna', 8 => 'Bernd'] as $id => $name) {
            $this->givenParticipant($id, $name);
            $this->addMember()->handle(new AddMemberCommand($this->tippYearId, $id));
            $this->assignBetRow()->handle(
                new AssignBetRowCommand($id, $period->resourceId, [3, 12, 19, 27, 33, 45])
            );
        }

        $this->startTippYear($this->tippYearId);
    }

    public function testATicketWhoseFeesCannotAllBeChargedIsNotHandedIn(): void
    {
        $before = $this->snapshot();
        $command = $this->aTicket();

        $handler = new SubmitTicketHandler(
            $this->tickets,
            $this->tippYears,
            $this->betRows,
            $this->feesThatFailFor(8),
            $this->notificationQueue,
            $this->transaction
        );

        $this->assertBreaks(static fn () => $handler->handle($command));
        self::assertSame($before, $this->snapshot(), 'neither the ticket nor the first fee may stay');

        // The point of it all: the period is free, so trying again works
        $this->submitTicket()->handle($command);

        self::assertSame(
            ['tickets' => 1, 'fees' => 2],
            $this->db->fetchOne('SELECT (SELECT COUNT(*) FROM ticket) AS tickets, (SELECT COUNT(*) FROM fee) AS fees')
        );
    }

    public function testADrawWhoseRowsCannotBeEvaluatedIsNotRecorded(): void
    {
        $this->submitTicket()->handle($this->aTicket());
        $before = $this->snapshot();

        $draws = $this->drawsThatCannotSaveMatches();
        $handler = new RecordDrawHandler(
            $draws,
            $this->tippYears,
            new EvaluateDrawRows($draws, $this->tickets),
            $this->transaction
        );

        $this->assertBreaks(fn () => $handler->handle($this->aDraw()));
        self::assertSame($before, $this->snapshot());
    }

    public function testACorrectionWhoseRowsCannotBeEvaluatedChangesNothing(): void
    {
        $drawId = $this->givenAnEvaluatedTicket();
        $before = $this->snapshot();

        $draws = $this->drawsThatCannotSaveMatches();
        $handler = new CorrectDrawHandler(
            $draws,
            $this->tippYears,
            new EvaluateDrawRows($draws, $this->tickets),
            $this->transaction
        );

        $this->assertBreaks(
            static fn () => $handler->handle(new CorrectDrawCommand($drawId, '2026-01-07', [1, 2, 4, 5, 6, 7], 1))
        );
        self::assertSame($before, $this->snapshot(), 'the old numbers and the hits that belong to them');
    }

    public function testWinningsThatCannotBeAttributedAreNotBooked(): void
    {
        $drawId = $this->givenAnEvaluatedTicket();
        $before = $this->snapshot();

        $draws = $this->drawsThatCannotSaveMatches();
        $handler = new RecordDrawWinningsHandler(
            $draws,
            $this->tippYears,
            new BookDrawWinnings($draws, $this->tickets, $this->transaction)
        );

        $this->assertBreaks(
            static fn () => $handler->handle(new RecordDrawWinningsCommand($drawId, 100.00))
        );
        self::assertSame($before, $this->snapshot());
        self::assertSame(Draw::DRAWN, $this->draws->find($drawId)?->status());
    }

    /** Shares with a fee taken off that is still open would charge it twice. */
    public function testADistributionThatCannotSettleEveryFeeIsNotBooked(): void
    {
        $this->givenAnEvaluatedTicket();
        $this->evaluateRemainingDraws($this->tippYearId);
        $this->closeTippYear($this->tippYearId);
        $before = $this->snapshot();
        $command = new DistributePayoutCommand($this->tippYearId, true);
        $later = new DateTimeImmutable('2027-01-01');

        $handler = new DistributePayoutHandler(
            $this->tippYears,
            $this->draws,
            new SettleOpenFees($this->feesThatFailFor(8)),
            $this->transaction
        );

        $this->assertBreaks(static fn () => $handler->handle($command, $later));
        self::assertSame($before, $this->snapshot());

        $this->distributePayout()->handle($command, $later);
        self::assertSame([], $this->fees->findOpenOf($this->tippYearId));
    }

    /** Joining rather than committing early is what makes the outer one mean anything. */
    public function testANestedTransactionLeavesTheCommitToTheOuterOne(): void
    {
        $before = $this->snapshot();

        $this->assertBreaks(function (): void {
            $this->transaction->run(function (): void {
                $this->transaction->run(fn () => $this->submitTicket()->handle($this->aTicket()));

                throw new RuntimeException('injected');
            });
        });

        self::assertSame($before, $this->snapshot());
    }

    private function aTicket(): SubmitTicketCommand
    {
        return new SubmitTicketCommand($this->tippYearId, '2026-01-01', 4, DrawSchedule::BOTH);
    }

    private function aDraw(): RecordDrawCommand
    {
        return new RecordDrawCommand($this->tippYearId, '2026-01-07', [3, 12, 19, 27, 40, 41], 4);
    }

    /** A ticket and a draw whose rows have been worked out, winnings pending. */
    private function givenAnEvaluatedTicket(): int
    {
        $this->submitTicket()->handle($this->aTicket());
        $draw = $this->recordDraw()->handle($this->aDraw());
        self::assertNotNull($draw->resourceId);

        return $draw->resourceId;
    }

    private function feesThatFailFor(int $participantId): FeeRepositoryInterface
    {
        $fees = self::createStub(FeeRepositoryInterface::class);
        $fees->method('nextIdentity')->willReturnCallback($this->fees->nextIdentity(...));
        $fees->method('findOpenOf')->willReturnCallback($this->fees->findOpenOf(...));
        $fees->method('save')->willReturnCallback(function (Fee $fee) use ($participantId): void {
            if ($fee->participantId() === $participantId) {
                throw new RuntimeException('injected');
            }

            $this->fees->save($fee);
        });

        return $fees;
    }

    private function drawsThatCannotSaveMatches(): DrawRepositoryInterface
    {
        $draws = self::createStub(DrawRepositoryInterface::class);
        $draws->method('find')->willReturnCallback($this->draws->find(...));
        $draws->method('nextIdentity')->willReturnCallback($this->draws->nextIdentity(...));
        $draws->method('save')->willReturnCallback($this->draws->save(...));
        $draws->method('clearRowMatches')->willReturnCallback($this->draws->clearRowMatches(...));
        $draws->method('saveRowMatches')->willThrowException(new RuntimeException('injected'));

        return $draws;
    }

    /** @param callable(): mixed $work */
    private function assertBreaks(callable $work): void
    {
        try {
            $work();
        } catch (RuntimeException $e) {
            self::assertSame('injected', $e->getMessage());

            return;
        }

        self::fail('The injected failure did not surface');
    }

    /**
     * Every row of every table such a command can touch.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $rows = [];

        foreach (self::TABLES as $table) {
            $rows[$table] = $this->db->fetchAll("SELECT * FROM $table ORDER BY 1");
        }

        return $rows;
    }
}
