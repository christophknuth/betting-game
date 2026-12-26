<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Application;

use BettingGame\Application\Command\AddMemberHandler;
use BettingGame\Application\Command\AssignBetRowHandler;
use BettingGame\Application\Command\AssignSuccessorHandler;
use BettingGame\Application\Command\BookDrawWinnings;
use BettingGame\Application\Command\ChangeParticipantStatusHandler;
use BettingGame\Application\Command\ChangeTippYearStatusCommand;
use BettingGame\Application\Command\ChangeTippYearStatusHandler;
use BettingGame\Application\Command\CorrectDrawHandler;
use BettingGame\Application\Command\CorrectPayoutHandler;
use BettingGame\Application\Command\CorrectTicketHandler;
use BettingGame\Application\Command\CreateBetPeriodHandler;
use BettingGame\Application\Command\EvaluateDrawRows;
use BettingGame\Application\Command\CreateParticipantHandler;
use BettingGame\Application\Command\CreateTippYearHandler;
use BettingGame\Application\Command\DistributePayoutHandler;
use BettingGame\Application\Command\RecordDrawCommand;
use BettingGame\Application\Command\RecordDrawHandler;
use BettingGame\Application\Command\RecordDrawWinningsCommand;
use BettingGame\Application\Command\RecordDrawWinningsHandler;
use BettingGame\Application\Command\RecordFeePaymentHandler;
use BettingGame\Application\Command\RegisterParticipantHandler;
use BettingGame\Application\Command\RenameParticipantHandler;
use BettingGame\Application\Command\SetParticipantEmailHandler;
use BettingGame\Application\Command\SettleOpenFees;
use BettingGame\Application\Command\SubmitTicketHandler;
use BettingGame\Application\Query\GetBetPeriodsHandler;
use BettingGame\Application\Query\GetBetRowHandler;
use BettingGame\Application\Query\GetDrawQuotesHandler;
use BettingGame\Application\Query\GetDrawsHandler;
use BettingGame\Application\Query\GetFeesHandler;
use BettingGame\Application\Query\GetMembershipsHandler;
use BettingGame\Application\Query\GetMyRegistrationHandler;
use BettingGame\Application\Query\GetParticipantFeesHandler;
use BettingGame\Application\Query\GetParticipantsHandler;
use BettingGame\Application\Query\GetPayoutHandler;
use BettingGame\Application\Query\GetPayoutShareHandler;
use BettingGame\Application\Query\GetPeriodBetRowsHandler;
use BettingGame\Application\Query\GetTicketsHandler;
use BettingGame\Application\Query\GetTippYearsHandler;
use BettingGame\Application\Notification\ComposeMail;
use BettingGame\Application\Notification\MailSettings;
use BettingGame\Application\Notification\NotificationQueue;
use BettingGame\Application\Notification\SendNotifications;
use BettingGame\Application\Projection\ProjectionManager;
use BettingGame\Domain\Model\Draw;
use BettingGame\Domain\ValueObject\TippYearStatus;
use BettingGame\Infrastructure\Persistence\BetPeriodRepository;
use BettingGame\Infrastructure\Persistence\BetRowRepository;
use BettingGame\Infrastructure\Persistence\CommandLogRepository;
use BettingGame\Infrastructure\Persistence\DrawImportRepository;
use BettingGame\Infrastructure\Persistence\DrawRepository;
use BettingGame\Infrastructure\Persistence\FeeRepository;
use BettingGame\Infrastructure\Persistence\NotificationRepository;
use BettingGame\Infrastructure\Persistence\ParticipantContactRepository;
use BettingGame\Infrastructure\Persistence\ParticipantRepository;
use BettingGame\Infrastructure\Persistence\PdoTransaction;
use BettingGame\Infrastructure\Persistence\ProjectionStateRepository;
use BettingGame\Infrastructure\Persistence\TicketRepository;
use BettingGame\Infrastructure\Persistence\TippYearRepository;
use BettingGame\Infrastructure\Projection\BetPeriodProjector;
use BettingGame\Infrastructure\Projection\BetRowProjector;
use BettingGame\Infrastructure\Projection\DrawProjector;
use BettingGame\Infrastructure\Projection\FeeProjector;
use BettingGame\Infrastructure\Projection\ParticipantProjector;
use BettingGame\Infrastructure\Projection\TicketProjector;
use BettingGame\Infrastructure\Projection\TippYearProjector;
use BettingGame\Tests\Integration\IntegrationTestCase;
use BettingGame\Tests\Support\RecordingMailer;
use Psr\Log\LoggerInterface;

/**
 * Handlers wired to real repositories against a real database.
 *
 * Mocking the repositories here would test almost nothing: the interesting
 * parts of these handlers are which rows a query returns, which unique key
 * fires and whether a projection ends up consistent - all of which only a
 * database can answer.
 */
abstract class ApplicationTestCase extends IntegrationTestCase
{
    protected TippYearRepository $tippYears;
    protected BetPeriodRepository $betPeriods;
    protected BetRowRepository $betRows;
    protected TicketRepository $tickets;
    protected DrawRepository $draws;
    protected DrawImportRepository $drawImports;
    protected FeeRepository $fees;
    protected ParticipantRepository $participants;
    protected ParticipantContactRepository $contacts;
    protected NotificationRepository $notifications;
    protected NotificationQueue $notificationQueue;
    protected RecordingMailer $mailer;
    protected CommandLogRepository $commandLog;
    protected ProjectionStateRepository $projectionState;
    protected PdoTransaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectionState = new ProjectionStateRepository($this->db);

        // Every repository records how far its read model is current as it
        // writes, so the state repository has to exist before them.
        $this->tippYears = new TippYearRepository($this->db, $this->eventStore, $this->projectionState);
        $this->betPeriods = new BetPeriodRepository($this->db, $this->eventStore, $this->projectionState);
        $this->betRows = new BetRowRepository($this->db, $this->eventStore, $this->projectionState);
        $this->tickets = new TicketRepository($this->db, $this->eventStore, $this->projectionState);
        $this->draws = new DrawRepository($this->db, $this->eventStore, $this->projectionState);
        $this->fees = new FeeRepository($this->db, $this->eventStore, $this->projectionState);
        $this->participants = new ParticipantRepository($this->db, $this->eventStore, $this->projectionState);
        $this->contacts = new ParticipantContactRepository($this->db);
        $this->notifications = new NotificationRepository($this->db);
        $this->notificationQueue = new NotificationQueue($this->notifications, true);
        $this->mailer = new RecordingMailer();
        $this->commandLog = new CommandLogRepository($this->db);
        $this->drawImports = new DrawImportRepository($this->db);
        $this->transaction = new PdoTransaction($this->db);
    }

    /**
     * Every projector, in the same set the container wires up.
     */
    protected function projections(): ProjectionManager
    {
        return new ProjectionManager($this->eventStore, $this->projectionState, [
            new ParticipantProjector($this->db),
            new TippYearProjector($this->db),
            new BetPeriodProjector($this->db),
            new BetRowProjector($this->db),
            new TicketProjector($this->db),
            new DrawProjector($this->db),
            new FeeProjector($this->db),
        ]);
    }

    // --- Commands ---

    protected function createTippYear(): CreateTippYearHandler
    {
        return new CreateTippYearHandler($this->tippYears);
    }

    protected function createBetPeriod(): CreateBetPeriodHandler
    {
        return new CreateBetPeriodHandler($this->betPeriods, $this->tippYears);
    }

    protected function addMember(): AddMemberHandler
    {
        return new AddMemberHandler($this->tippYears, $this->participants);
    }

    protected function createParticipant(): CreateParticipantHandler
    {
        return new CreateParticipantHandler($this->participants);
    }

    protected function renameParticipant(): RenameParticipantHandler
    {
        return new RenameParticipantHandler($this->participants);
    }

    protected function registerParticipant(): RegisterParticipantHandler
    {
        return new RegisterParticipantHandler(
            $this->participants,
            $this->contacts,
            $this->notificationQueue,
            $this->transaction
        );
    }

    protected function setParticipantEmail(): SetParticipantEmailHandler
    {
        return new SetParticipantEmailHandler($this->participants, $this->contacts);
    }

    protected function changeParticipantStatus(): ChangeParticipantStatusHandler
    {
        return new ChangeParticipantStatusHandler($this->participants, $this->notificationQueue, $this->transaction);
    }

    protected function sendNotifications(LoggerInterface $logger): SendNotifications
    {
        return new SendNotifications(
            $this->notifications,
            new ComposeMail(
                $this->participants,
                $this->contacts,
                $this->fees,
                $this->tickets,
                new MailSettings('kassenwart@example.org, vertretung@example.org', 'https://lotto.example.org/')
            ),
            $this->mailer,
            $logger
        );
    }

    protected function assignBetRow(): AssignBetRowHandler
    {
        return new AssignBetRowHandler($this->betRows, $this->betPeriods, $this->participants);
    }

    protected function submitTicket(): SubmitTicketHandler
    {
        return new SubmitTicketHandler(
            $this->tickets,
            $this->tippYears,
            $this->betRows,
            $this->fees,
            $this->notificationQueue,
            $this->transaction
        );
    }

    protected function correctTicket(): CorrectTicketHandler
    {
        return new CorrectTicketHandler(
            $this->tickets,
            $this->tippYears,
            $this->draws,
            $this->fees,
            $this->evaluateDrawRows(),
            $this->transaction
        );
    }

    protected function recordDraw(): RecordDrawHandler
    {
        return new RecordDrawHandler(
            $this->draws,
            $this->tippYears,
            $this->evaluateDrawRows(),
            $this->transaction
        );
    }

    protected function correctDraw(): CorrectDrawHandler
    {
        return new CorrectDrawHandler(
            $this->draws,
            $this->tippYears,
            $this->evaluateDrawRows(),
            $this->transaction
        );
    }

    /** B-22: the step both of them share, so both reach the same rows. */
    protected function evaluateDrawRows(): EvaluateDrawRows
    {
        return new EvaluateDrawRows($this->draws, $this->tickets);
    }

    protected function recordDrawWinnings(): RecordDrawWinningsHandler
    {
        return new RecordDrawWinningsHandler($this->draws, $this->tippYears, $this->bookDrawWinnings());
    }

    protected function bookDrawWinnings(): BookDrawWinnings
    {
        return new BookDrawWinnings($this->draws, $this->tickets, $this->transaction);
    }

    protected function correctPayout(): CorrectPayoutHandler
    {
        return new CorrectPayoutHandler(
            $this->tippYears,
            $this->draws,
            $this->bookDrawWinnings(),
            $this->fees,
            new SettleOpenFees($this->fees),
            $this->transaction
        );
    }

    protected function recordFeePayment(): RecordFeePaymentHandler
    {
        return new RecordFeePaymentHandler($this->fees);
    }

    protected function distributePayout(): DistributePayoutHandler
    {
        return new DistributePayoutHandler(
            $this->tippYears,
            $this->draws,
            new SettleOpenFees($this->fees),
            $this->transaction
        );
    }

    protected function changeTippYearStatusHandler(): ChangeTippYearStatusHandler
    {
        return new ChangeTippYearStatusHandler($this->tippYears);
    }

    protected function assignSuccessor(): AssignSuccessorHandler
    {
        return new AssignSuccessorHandler($this->tippYears);
    }

    // --- Queries ---

    protected function getBetRow(): GetBetRowHandler
    {
        return new GetBetRowHandler($this->betRows, $this->betPeriods, $this->tippYears);
    }

    protected function getMemberships(): GetMembershipsHandler
    {
        return new GetMembershipsHandler($this->tippYears, $this->tickets);
    }

    protected function getParticipantFees(): GetParticipantFeesHandler
    {
        return new GetParticipantFeesHandler($this->fees);
    }

    protected function getParticipants(): GetParticipantsHandler
    {
        return new GetParticipantsHandler($this->participants, $this->contacts);
    }

    protected function myRegistration(): GetMyRegistrationHandler
    {
        return new GetMyRegistrationHandler($this->participants);
    }

    protected function getPayoutShare(): GetPayoutShareHandler
    {
        return new GetPayoutShareHandler($this->tippYears, $this->draws);
    }

    protected function getPayout(): GetPayoutHandler
    {
        return new GetPayoutHandler($this->tippYears, $this->draws, $this->participants);
    }

    protected function getDraws(): GetDrawsHandler
    {
        return new GetDrawsHandler($this->draws, $this->tippYears);
    }

    protected function getDrawQuotes(): GetDrawQuotesHandler
    {
        return new GetDrawQuotesHandler($this->drawImports, $this->tippYears);
    }

    protected function getTickets(): GetTicketsHandler
    {
        return new GetTicketsHandler($this->tickets, $this->tippYears);
    }

    protected function getPeriodBetRows(): GetPeriodBetRowsHandler
    {
        return new GetPeriodBetRowsHandler($this->betRows, $this->betPeriods);
    }

    protected function getTippYears(): GetTippYearsHandler
    {
        return new GetTippYearsHandler($this->tippYears);
    }

    protected function getBetPeriods(): GetBetPeriodsHandler
    {
        return new GetBetPeriodsHandler($this->betPeriods, $this->tippYears);
    }

    protected function getFees(): GetFeesHandler
    {
        return new GetFeesHandler($this->fees);
    }

    /**
     * Moves a tipp year into `running`, which is the only status that accepts
     * tickets.
     *
     * Deliberately through the handler rather than the aggregate: that way
     * every test that needs a running year also exercises the command behind
     * B-18, including the rule that only one year runs at a time.
     */
    protected function startTippYear(int $tippYearId): void
    {
        $this->changeTippYearStatus($tippYearId, TippYearStatus::RUNNING);
    }

    /**
     * Records and closes every draw the year's tickets still wait for, each
     * without winnings.
     *
     * A year is only distributed once they are all in (B-13), and most tests
     * care about one or two of them. Walks the calendar itself instead of
     * asking the production code which ones are missing - that answer is under
     * test.
     */
    protected function evaluateRemainingDraws(int $tippYearId): void
    {
        $year = $this->tippYears->find($tippYearId);
        self::assertNotNull($year);

        for ($day = $year->startDate(); $day <= $year->endDate(); $day = $day->modify('+1 day')) {
            if (!in_array($day->format('N'), ['3', '6'], true)) {
                continue;
            }

            if ($this->tickets->findCovering($tippYearId, $day) === null) {
                continue;
            }

            $draw = $this->draws->findByDate($day);

            $drawId = $draw?->id() ?? $this->recordDraw()->handle(
                new RecordDrawCommand($tippYearId, $day->format('Y-m-d'), [44, 45, 46, 47, 48, 49], 0)
            )->resourceId;
            self::assertNotNull($drawId);

            if ($draw === null || $draw->status() !== Draw::EVALUATED) {
                $this->recordDrawWinnings()->handle(new RecordDrawWinningsCommand($drawId, 0.0));
            }
        }
    }

    protected function closeTippYear(int $tippYearId): void
    {
        $this->changeTippYearStatus($tippYearId, TippYearStatus::CLOSED);
    }

    protected function changeTippYearStatus(int $tippYearId, string $status): void
    {
        $this->changeTippYearStatusHandler()
            ->handle(new ChangeTippYearStatusCommand($tippYearId, $status));
    }
}
