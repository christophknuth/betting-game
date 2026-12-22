<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\AddMemberCommand;
use BettingGame\Application\Command\CreateTippYearCommand;
use BettingGame\Presentation\Http\JsonResponse;
use DateTimeImmutable;

/**
 * Who may read which year through `GET /participants/{id}/payout-share`.
 *
 * The path names the participant, so `requireSelf()` was in place - but the
 * year is the caller's choice, and nothing asked whether they had played it. An
 * account that had merely registered could read what the syndicate had won in
 * every one of its years, which `GET /tipp-years/{id}/draws` refuses to say.
 */
final class PayoutShareAccessTest extends HttpTestCase
{
    /** The year today lies in. Anna plays it, Bernd does not. */
    private int $tippYearId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->givenParticipant(7, 'Anna');
        $this->givenParticipant(8, 'Bernd');

        $today = new DateTimeImmutable('today');
        $this->tippYearId = $this->givenYear($today->modify('-100 days'), $today->modify('+100 days'));

        $this->addMember()->handle(new AddMemberCommand($this->tippYearId, 7));
    }

    public function testAMemberSeesTheirYear(): void
    {
        $response = $this->shareOf(7, $this->token(7), $this->tippYearId);

        self::assertSame(200, $response->statusCode());
        self::assertSame(1, $response->data()['participantCount']);
    }

    public function testAParticipantOfAnotherYearIsRefused(): void
    {
        $response = $this->shareOf(8, $this->token(8), $this->tippYearId);

        self::assertSame(403, $response->statusCode());
        self::assertSame(
            'Den Gewinnanteil eines Tippjahres sehen nur dessen Teilnehmer',
            $response->data()['message']
        );
        self::assertArrayNotHasKey('totalWinnings', $response->data());
    }

    /** E1-01: having asked to join is not having joined. */
    public function testAPendingRegistrationIsRefused(): void
    {
        $newcomer = $this->accountToken('newcomer');
        $registration = $this->send('POST', '/registrations', $newcomer, ['displayName' => 'Clara']);
        self::assertSame(202, $registration->statusCode());
        $id = $registration->data()['resourceId'];
        self::assertIsInt($id);

        self::assertSame(403, $this->shareOf($id, $newcomer, $this->tippYearId)->statusCode());
        self::assertSame(404, $this->shareOf($id, $newcomer)->statusCode());
    }

    /** Their own distribution has an address of its own, this one is about the caller. */
    public function testAnAdministratorWhoDoesNotPlayIsRefusedAsWell(): void
    {
        self::assertSame(403, $this->shareOf(8, $this->token(8, ['admin']), $this->tippYearId)->statusCode());
    }

    /** Whoever played a year may still look up what they got out of it. */
    public function testAMembershipThatHasEndedStillOpensItsYear(): void
    {
        $this->db->execute("UPDATE membership SET status = 'ended', left_at = NOW()");

        self::assertSame(200, $this->shareOf(7, $this->token(7), $this->tippYearId)->statusCode());
        self::assertSame(200, $this->shareOf(7, $this->token(7))->statusCode());
    }

    /** Otherwise the status code would tell an outsider which years there are. */
    public function testAnUnknownYearLooksTheSameToAnOutsider(): void
    {
        self::assertSame(
            $this->shareOf(8, $this->token(8), $this->tippYearId)->data(),
            $this->shareOf(8, $this->token(8), 999)->data()
        );
        self::assertSame(403, $this->shareOf(8, $this->token(8), 999)->statusCode());
    }

    public function testWithoutAYearAMemberGetsTheOneTodayLiesIn(): void
    {
        $response = $this->shareOf(7, $this->token(7));

        self::assertSame(200, $response->statusCode());
        self::assertSame($this->tippYearId, $response->data()['tippYearId']);
    }

    /**
     * Not a refusal: they asked for theirs, and there is none. The page shows a
     * 404 as an answer and a 403 as a failure.
     */
    public function testWithoutAYearSomebodyWhoPlaysNoneIsToldSo(): void
    {
        $outsider = $this->shareOf(8, $this->token(8));

        self::assertSame(404, $outsider->statusCode());
        self::assertSame('Keine Teilnahme am laufenden Tippjahr', $outsider->data()['message']);

        // And the same where no year runs at all
        $this->db->execute("UPDATE tipp_year SET start_date = '2020-01-01', end_date = '2020-12-31'");

        self::assertSame($outsider->data(), $this->shareOf(8, $this->token(8))->data());
    }

    private function givenYear(DateTimeImmutable $start, DateTimeImmutable $end): int
    {
        $year = $this->createTippYear()->handle(
            new CreateTippYearCommand('Tippjahr', $start->format('Y-m-d'), $end->format('Y-m-d'), 1.20)
        );
        self::assertNotNull($year->resourceId);

        return $year->resourceId;
    }

    private function shareOf(int $participantId, string $token, ?int $tippYearId = null): JsonResponse
    {
        return $this->send(
            'GET',
            "/participants/$participantId/payout-share" . ($tippYearId === null ? '' : "?tippYearId=$tippYearId"),
            $token,
            [],
            ['Accept-Language' => 'de']
        );
    }
}
