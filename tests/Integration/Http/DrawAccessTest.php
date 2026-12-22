<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\AddMemberCommand;
use BettingGame\Application\Command\CreateTippYearCommand;

/**
 * Who may read `GET /tipp-years/{id}/draws`.
 *
 * It is the one participant route whose path names no participant, so
 * `requireSelf()` has nothing to compare - and for a while nothing took its
 * place. Any account could read it, and the realm hands out accounts to
 * anybody: B-24 had by then put the name and the numbers of every member into
 * the answer.
 */
final class DrawAccessTest extends HttpTestCase
{
    private int $tippYearId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->givenParticipant(7, 'Anna');
        $this->givenParticipant(8, 'Bernd');

        $year = $this->createTippYear()->handle(
            new CreateTippYearCommand('Tippjahr 2026', '2026-01-01', '2026-12-31', 1.20)
        );
        self::assertNotNull($year->resourceId);
        $this->tippYearId = $year->resourceId;

        $this->addMember()->handle(new AddMemberCommand($this->tippYearId, 7));
    }

    public function testAMemberSeesTheDraws(): void
    {
        self::assertSame(200, $this->statusFor($this->token(7)));
    }

    public function testAnAdministratorSeesThemWithoutBeingAMember(): void
    {
        self::assertSame(200, $this->statusFor($this->token(null, ['admin'])));
    }

    public function testAnAccountWithoutAParticipantIsRefused(): void
    {
        self::assertSame(403, $this->statusFor($this->accountToken('somebody-from-the-internet')));
    }

    /** E1-01: having asked to join is not having joined. */
    public function testAPendingRegistrationIsRefused(): void
    {
        $newcomer = $this->accountToken('newcomer');

        self::assertSame(202, $this->send('POST', '/registrations', $newcomer, [
            'displayName' => 'Clara',
        ])->statusCode());

        self::assertSame(403, $this->statusFor($newcomer));
    }

    public function testAParticipantOfAnotherYearIsRefused(): void
    {
        $response = $this->send(
            'GET',
            "/tipp-years/{$this->tippYearId}/draws",
            $this->token(8),
            [],
            ['Accept-Language' => 'de']
        );

        self::assertSame(403, $response->statusCode());
        self::assertSame(
            'Die Ziehungen und Tippscheine eines Tippjahres sehen nur dessen Teilnehmer',
            $response->data()['message']
        );
    }

    /** Whoever played a year may still look up how it went. */
    public function testAMembershipThatHasEndedStillOpensItsYear(): void
    {
        $this->db->execute("UPDATE membership SET status = 'ended', left_at = NOW()");

        self::assertSame(200, $this->statusFor($this->token(7)));
    }

    /**
     * The same answer whether the year exists or not - otherwise the status
     * code would tell an outsider which ones do.
     */
    public function testAnUnknownYearLooksTheSameToAnOutsider(): void
    {
        self::assertSame(403, $this->send('GET', '/tipp-years/999/draws', $this->token(8))->statusCode());
    }

    private function statusFor(string $token): int
    {
        return $this->send('GET', "/tipp-years/{$this->tippYearId}/draws", $token)->statusCode();
    }
}
