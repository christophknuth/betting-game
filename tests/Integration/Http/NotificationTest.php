<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\AddMemberCommand;
use BettingGame\Application\Command\AssignBetRowCommand;
use BettingGame\Application\Command\CreateBetPeriodCommand;
use BettingGame\Application\Command\CreateTippYearCommand;
use BettingGame\Application\Notification\Mail;
use BettingGame\Application\Notification\NotificationQueue;
use BettingGame\Domain\Model\Participant;
use BettingGame\Domain\ValueObject\DisplayName;
use BettingGame\Domain\ValueObject\EmailAddress;
use BettingGame\Infrastructure\Persistence\Db;
use BettingGame\Infrastructure\Persistence\NotificationRepository;
use BettingGame\Support\Row;
use Monolog\Logger;
use PDO;

/**
 * B-34: who gets a mail, what it says, and what becomes of one that fails.
 *
 * The mail server is a stand-in, everything up to it is not. What a real server
 * makes of it is checked against Mailpit, by hand.
 */
final class NotificationTest extends HttpTestCase
{
    // --- A registration ---

    public function testTheAdministratorsHearOfARegistration(): void
    {
        $this->register();
        self::assertSame([], $this->mailer->sent, 'the one who asked is not kept waiting for a mail server');

        $this->kernel->terminate();

        self::assertSame(['kassenwart@example.org', 'vertretung@example.org'], $this->mailer->recipients());
        self::assertSame('Neue Anmeldung: Erika Mustermann', $this->mailer->sent[0]->subject);
        self::assertSame(
            <<<'TEXT'
            Erika Mustermann möchte bei der Tippgemeinschaft mitspielen.

            Annehmen oder ablehnen:
            https://lotto.example.org/admin/participants

            TEXT,
            $this->mailer->sent[0]->text
        );
    }

    public function testNobodyIsAskedToDecideWhatIsDecided(): void
    {
        $id = $this->register();
        $this->setActive($id, false);

        $this->kernel->terminate();

        self::assertSame([], $this->mailer->sent);
        self::assertSame(['registration_received' => 'skipped'], $this->statuses());
    }

    // --- Its approval ---

    public function testAnApprovedRegistrationIsAnswered(): void
    {
        $id = $this->register();
        $this->setActive($id, true);

        $this->kernel->terminate();

        self::assertSame(['erika@example.org'], $this->mailer->recipients());
        self::assertSame('Du bist dabei', $this->mailer->sent[0]->subject);
        self::assertStringStartsWith(
            "Hallo Erika Mustermann,\n\ndeine Anmeldung bei der Tippgemeinschaft ist angenommen.",
            $this->mailer->sent[0]->text
        );
    }

    public function testARefusalAndAReturnAreNoApproval(): void
    {
        $id = $this->register();
        $this->setActive($id, false);
        $this->setActive($id, true);

        $this->givenParticipant(8, 'Bernd');
        $this->contacts->saveEmail(8, new EmailAddress('bernd@example.org'));
        $this->setActive(8, false);
        $this->setActive(8, true);

        self::assertSame(['registration_received'], array_keys($this->statuses()));
    }

    // --- A fee ---

    public function testEverybodyOnATicketIsToldTheirOwnFee(): void
    {
        $this->submitATicket();

        $this->kernel->terminate();

        // 2 rows x 8 draws x 1.20, and 1.01 on top: the first carries the odd cent
        self::assertSame(['anna@example.org', 'bernd@example.org'], $this->mailer->recipients());
        self::assertSame(
            ['Neue Gebühr: 10,11 €', 'Neue Gebühr: 10,10 €'],
            array_map(static fn (Mail $mail): string => $mail->subject, $this->mailer->sent)
        );
        self::assertSame(
            <<<'TEXT'
            Hallo Anna,

            für den Tippschein vom 01.01.2026 bis 28.01.2026 ist deine Gebühr fällig.

            Betrag: 10,11 €
            Zu zahlen bis: 28.01.2026

            Deine Gebühren:
            https://lotto.example.org/fees

            Du möchtest keine E-Mails mehr bekommen? Sag dem Administrator Bescheid, er löscht deine Adresse.

            TEXT,
            $this->mailer->sent[0]->text
        );
    }

    public function testWithoutAnAddressThereIsNoMail(): void
    {
        $this->submitATicket();
        $this->contacts->saveEmail(8, null);

        $this->kernel->terminate();

        self::assertSame(['anna@example.org'], $this->mailer->recipients());

        // Entering one later does not bring back what has been let go
        $this->contacts->saveEmail(8, new EmailAddress('bernd@example.org'));
        self::assertNull($this->sendAgain());
    }

    // --- When it does not get through ---

    public function testAMailThatFailedIsSentWithTheNextRunAndOnlyOnce(): void
    {
        $this->submitATicket();
        $this->mailer->refuses = ['bernd@example.org'];
        $this->kernel->terminate();
        self::assertSame(['anna@example.org'], $this->mailer->recipients());

        $this->mailer->refuses = [];
        self::assertSame('Mails: 1 sent, 0 not needed, 0 to be tried again, 0 given up', $this->sendAgain());
        self::assertSame(['anna@example.org', 'bernd@example.org'], $this->mailer->recipients());

        self::assertNull($this->sendAgain(), 'nothing is left');
    }

    public function testAFeePaidInTheMeantimeIsNotAskedForAgain(): void
    {
        $this->submitATicket();
        $this->mailer->refuses = ['*'];
        $this->kernel->terminate();
        $this->mailer->refuses = [];

        $fee = $this->fees->findByParticipant(7)[0];
        self::assertSame(202, $this->send(
            'PUT',
            '/admin/fees/' . Row::int($fee, 'fee_id') . '/payment',
            $this->token(1, ['admin']),
            ['paymentStatus' => 'paid']
        )->statusCode());

        $this->sendAgain();

        self::assertSame(['bernd@example.org'], $this->mailer->recipients());
    }

    public function testAfterFiveAttemptsItIsGivenUpAndTheLogSaysSoWithoutTheAddress(): void
    {
        $this->submitATicket();
        $this->mailer->refuses = ['bernd@example.org'];

        for ($i = 1; $i <= 6; $i++) {
            $this->sendAgain();
        }

        self::assertSame(1 + 5, $this->mailer->asked, 'Anna once, Bernd five times');
        self::assertCount(4, $this->logged('Mail not sent'));
        self::assertCount(1, $this->logged('Mail given up'));

        $reason = $this->logged('Mail given up')[0]['reason'];
        self::assertSame('550 5.1.1 <(address)>: user unknown', $reason);
    }

    public function testAServerThatTakesNothingIsNotAskedForEverybody(): void
    {
        foreach (range(11, 15) as $id) {
            $this->givenParticipant($id, "Person $id");
            $this->contacts->saveEmail($id, new EmailAddress("person$id@example.org"));
            $this->notificationQueue->registrationApproved($id);
        }
        $this->mailer->refuses = ['*'];

        self::assertSame('Mails: 0 sent, 0 not needed, 3 to be tried again, 0 given up', $this->sendAgain());
        self::assertSame(3, $this->mailer->asked);

        // And the ones it never got to are first in line
        $this->mailer->refuses = [];
        $this->sendAgain();
        self::assertSame('person14@example.org', $this->mailer->recipients()[0]);
        self::assertCount(5, $this->mailer->sent);
    }

    public function testOnlyOneRunSendsAtATime(): void
    {
        $this->givenParticipant(8, 'Bernd');
        $this->contacts->saveEmail(8, new EmailAddress('bernd@example.org'));
        $this->notificationQueue->registrationApproved(8);

        $other = new NotificationRepository(new Db($this->anotherConnection()));
        $ran = $other->exclusively(function (): void {
            self::assertNull($this->sendAgain());
        });

        self::assertTrue($ran);
        self::assertSame([], $this->mailer->sent);
        self::assertNotNull($this->sendAgain(), 'and afterwards the way is free');
        self::assertCount(1, $this->mailer->sent);
    }

    // --- What must not send anything ---

    public function testWhileMailIsOffNothingIsKeptForLater(): void
    {
        $queue = new NotificationQueue($this->notifications, false);

        $queue->registrationReceived(1);
        $queue->registrationApproved(1);
        $queue->feeCharged(1);

        self::assertFalse($queue->wasUsed());
        self::assertSame([], $this->statuses());
    }

    public function testARebuildSendsNothingAgain(): void
    {
        $this->submitATicket();
        $this->kernel->terminate();
        self::assertCount(2, $this->mailer->sent);

        $this->projections()->rebuildAll();

        self::assertNull($this->sendAgain());
    }

    // --- Helpers ---

    private function sendAgain(): ?string
    {
        return $this->sendNotifications(new Logger('test', [$this->logRecords]))->run();
    }

    private function register(): int
    {
        $account = $this->accountToken('account', [], [
            'email' => 'erika@example.org',
            'email_verified' => true,
        ]);
        $response = $this->send('POST', '/registrations', $account, ['displayName' => 'Erika Mustermann']);

        self::assertIsInt($response->data()['resourceId']);

        return $response->data()['resourceId'];
    }

    private function setActive(int $participantId, bool $isActive): void
    {
        self::assertSame(202, $this->send(
            'PUT',
            "/admin/participants/$participantId/status",
            $this->token(1, ['admin']),
            ['isActive' => $isActive]
        )->statusCode());
    }

    /** Four weeks from 1 January 2026, for Anna and Bernd. */
    private function submitATicket(): void
    {
        $year = $this->createTippYear()->handle(
            new CreateTippYearCommand('Tippjahr 2026', '2026-01-01', '2026-12-31', 1.20, 0.60, 1.01)
        )->resourceId;
        self::assertNotNull($year);
        $period = $this->createBetPeriod()->handle(
            new CreateBetPeriodCommand($year, '2026', '2026-01-01', '2026-12-31')
        )->resourceId;
        self::assertNotNull($period);

        foreach ([7 => 'Anna', 8 => 'Bernd'] as $id => $name) {
            $this->participants->save(Participant::create($id, null, new DisplayName($name), true));
            $this->contacts->saveEmail($id, new EmailAddress(strtolower($name) . '@example.org'));
            $this->addMember()->handle(new AddMemberCommand($year, $id));
            $this->assignBetRow()->handle(new AssignBetRowCommand($id, $period, [3, 12, 19, 27, 33, 45]));
        }

        $this->startTippYear($year);

        self::assertSame(202, $this->send(
            'POST',
            "/admin/tipp-years/$year/tickets",
            $this->token(1, ['admin']),
            ['periodStart' => '2026-01-01', 'durationWeeks' => 4, 'drawDays' => 'both']
        )->statusCode());
    }

    /** @return array<string, string> kind => status */
    private function statuses(): array
    {
        $statuses = [];

        foreach ($this->db->fetchAll('SELECT kind, status FROM notification ORDER BY 1') as $row) {
            $statuses[Row::string($row, 'kind')] = Row::string($row, 'status');
        }

        return $statuses;
    }

    /** @return list<array<mixed>> the context of every record with this message */
    private function logged(string $message): array
    {
        $contexts = [];

        foreach ($this->logRecords->getRecords() as $record) {
            if ($record->message === $message) {
                $contexts[] = $record->context;
            }
        }

        return $contexts;
    }

    private function anotherConnection(): PDO
    {
        return new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                getenv('DB_HOST') ?: '127.0.0.1',
                getenv('DB_PORT') ?: '3306',
                getenv('DB_DATABASE') ?: 'betting_game_test'
            ),
            getenv('DB_USERNAME') ?: 'root',
            getenv('DB_PASSWORD') ?: 'secret',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
}
