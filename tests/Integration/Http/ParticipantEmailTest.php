<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\RegisterParticipantCommand;
use BettingGame\Application\Command\RegisterParticipantHandler;
use BettingGame\Domain\Repository\ParticipantContactRepositoryInterface;
use BettingGame\Domain\ValueObject\EmailAddress;
use BettingGame\Presentation\Http\JsonResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * B-33: where a participant can be written to, and what must not become of it.
 *
 * Two promises carry this. Nobody is written to at an address the realm has not
 * checked or an administrator has not entered, and an address that was removed
 * is gone - from the log tables as well.
 */
final class ParticipantEmailTest extends HttpTestCase
{
    private const EMAIL = 'erika@example.org';

    public function testAVerifiedAddressComesAlongWithTheRegistration(): void
    {
        $id = $this->register(['email' => self::EMAIL, 'email_verified' => true]);

        self::assertSame(self::EMAIL, $this->emailInRoster($id));
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('accountsWithoutAUsableAddress')]
    public function testWithoutAUsableAddressTheRegistrationStillWorks(array $claims): void
    {
        self::assertNull($this->emailInRoster($this->register($claims)));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function accountsWithoutAUsableAddress(): array
    {
        return [
            'none at all' => [[]],
            'not verified' => [['email' => self::EMAIL, 'email_verified' => false]],
            'nothing said about it' => [['email' => self::EMAIL]],
            'verified by the look of it only' => [['email' => self::EMAIL, 'email_verified' => 'true']],
            'not one we can write to' => [['email' => 'erika', 'email_verified' => true]],
        ];
    }

    public function testTheBodyOfARegistrationNamesNoAddress(): void
    {
        $registered = $this->send('POST', '/registrations', $this->accountToken('account'), [
            'displayName' => 'Erika Mustermann',
            'email' => self::EMAIL,
        ]);

        self::assertSame(202, $registered->statusCode());
        self::assertSame([], $this->contacts->emails());
    }

    public function testTheAdministratorEntersChangesAndRemovesAnAddress(): void
    {
        $this->givenParticipant(7, 'Anna');
        $this->givenParticipant(8, 'Bernd');

        self::assertSame(202, $this->setEmail(8, 'bernd@example.org')->statusCode());
        self::assertSame(202, $this->setEmail(7, 'anna@example.org')->statusCode());
        self::assertSame(202, $this->setEmail(7, ' anna@example.com ')->statusCode());
        self::assertSame('anna@example.com', $this->emailInRoster(7));

        self::assertSame(202, $this->setEmail(7, null)->statusCode());
        self::assertNull($this->emailInRoster(7));
        self::assertSame('bernd@example.org', $this->emailInRoster(8), 'only the one that was asked for');
    }

    public function testWhatCannotBeAnAddressIsRefusedAndChangesNothing(): void
    {
        $this->givenParticipant(7, 'Anna');
        $this->setEmail(7, self::EMAIL);

        $refused = $this->send('PUT', '/admin/participants/7/email', $this->token(1, ['admin']), [
            'email' => 'anna-at-example',
        ], ['Accept-Language' => 'de']);

        self::assertSame(400, $refused->statusCode());
        self::assertSame('Ungültige E-Mail-Adresse', $refused->data()['message']);

        // Leaving the field out is a mistake, not a request to remove it
        $missing = $this->send('PUT', '/admin/participants/7/email', $this->token(1, ['admin']), [
            'mail' => null,
        ], ['Accept-Language' => 'de']);

        self::assertSame(400, $missing->statusCode());
        self::assertSame(
            'email muss angegeben werden und ein Text oder null sein',
            $missing->data()['message']
        );
        self::assertSame(self::EMAIL, $this->emailInRoster(7));
    }

    public function testSomebodyWhoDoesNotExistHasNoAddress(): void
    {
        self::assertSame(404, $this->setEmail(99, self::EMAIL)->statusCode());
        self::assertSame([], $this->contacts->emails());
    }

    public function testOnlyAnAdministratorSetsAnAddress(): void
    {
        $this->givenParticipant(7, 'Anna');

        $response = $this->send('PUT', '/admin/participants/7/email', $this->token(7), ['email' => self::EMAIL]);

        self::assertSame(403, $response->statusCode());
        self::assertSame([], $this->contacts->emails());
    }

    public function testAnAddressIsLeftInNoLog(): void
    {
        $id = $this->register(['email' => self::EMAIL, 'email_verified' => true]);
        $this->setEmail($id, 'erika@example.com');
        $this->setEmail($id, 'erika@example@org');
        $this->setEmail($id, null);

        foreach (['event_store', 'command_log', 'participant', 'participant_contact'] as $table) {
            self::assertStringNotContainsString(
                'erika@',
                json_encode($this->db->fetchAll("SELECT * FROM $table"), JSON_THROW_ON_ERROR),
                $table
            );
        }

        foreach ($this->logRecords->getRecords() as $record) {
            self::assertStringNotContainsString('erika@', json_encode($record, JSON_THROW_ON_ERROR));
        }
    }

    public function testARebuildLeavesTheAddressesAlone(): void
    {
        $id = $this->register(['email' => self::EMAIL, 'email_verified' => true]);

        $this->projections()->rebuild('participant_read_model');

        self::assertSame(self::EMAIL, $this->emailInRoster($id));
    }

    public function testARegistrationWhoseAddressCannotBeSavedIsNone(): void
    {
        $broken = new class implements ParticipantContactRepositoryInterface {
            public function emails(): array
            {
                return [];
            }

            public function emailOf(int $participantId): ?EmailAddress
            {
                return null;
            }

            public function saveEmail(int $participantId, ?EmailAddress $email): void
            {
                throw new RuntimeException('the address cannot be saved');
            }
        };

        try {
            (new RegisterParticipantHandler(
                $this->participants,
                $broken,
                $this->notificationQueue,
                $this->transaction
            ))->handle(new RegisterParticipantCommand('account', 'Erika Mustermann', self::EMAIL));
            self::fail('The registration went through');
        } catch (RuntimeException $e) {
            self::assertSame('the address cannot be saved', $e->getMessage());
        }

        self::assertNull($this->participants->findByKeycloakSubject('account'));
        self::assertSame([], $this->db->fetchAll('SELECT * FROM event_store'));
    }

    /** @param array<string, mixed> $claims */
    private function register(array $claims): int
    {
        $registered = $this->send('POST', '/registrations', $this->accountToken('account', [], $claims), [
            'displayName' => 'Erika Mustermann',
        ]);

        self::assertSame(202, $registered->statusCode());
        self::assertIsInt($registered->data()['resourceId']);

        return $registered->data()['resourceId'];
    }

    private function setEmail(int $participantId, ?string $email): JsonResponse
    {
        return $this->send(
            'PUT',
            "/admin/participants/$participantId/email",
            $this->token(1, ['admin']),
            ['email' => $email]
        );
    }

    private function emailInRoster(int $participantId): ?string
    {
        $roster = $this->send('GET', '/admin/participants', $this->token(1, ['admin']))->data()['participants'];
        self::assertIsArray($roster);

        foreach ($roster as $participant) {
            self::assertIsArray($participant);

            if ($participant['participantId'] === $participantId) {
                $email = $participant['email'];
                self::assertTrue($email === null || is_string($email));

                return $email;
            }
        }

        self::fail("Participant $participantId is not in the roster");
    }
}
