<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Presentation\Http\JsonResponse;
use BettingGame\Support\Row;

/**
 * B-13 and B-29: who gets what out of a year, and how a mistake in it is put
 * right.
 *
 * Three members, two tickets. Cara plays January and leaves; February carries
 * only Anna and Ben. January wins 90.00 and February 100.00 - figures that
 * divide without a remainder, so a wrong share is a wrong rule and not a cent.
 */
final class PayoutTest extends HttpTestCase
{
    private const ANNA = 7;
    private const BEN = 8;
    private const CARA = 9;

    private string $admin;
    private int $tippYearId;
    private int $januaryTicket;
    private int $januaryDraw;
    private int $februaryDraw;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->token(1, ['admin'], 'kassenwart');
        $rows = [
            self::ANNA => [3, 12, 19, 27, 33, 45],
            self::BEN => [1, 2, 4, 5, 6, 7],
            self::CARA => [8, 9, 10, 11, 13, 14],
        ];

        $this->tippYearId = $this->accepted($this->post('/admin/tipp-years', [
            'name' => 'Tippjahr 2026',
            'startDate' => '2026-01-01',
            'endDate' => '2026-12-31',
            'ticketCostPerRow' => 1.20,
        ]));
        $periodId = $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/bet-periods", [
            'name' => '2026',
            'startDate' => '2026-01-01',
            'endDate' => '2026-12-31',
        ]));

        foreach ($rows as $id => $numbers) {
            $this->givenParticipant($id, "Participant $id");
            $this->accepted($this->post(
                "/admin/tipp-years/{$this->tippYearId}/members",
                ['participantId' => $id]
            ));
            $this->accepted($this->put(
                "/admin/participants/$id/bet-row",
                ['betPeriodId' => $periodId, 'numbers' => $numbers]
            ));
        }

        $this->setYearStatus('running');

        $this->januaryTicket = $this->givenATicket('2026-01-01');
        $this->accepted($this->put('/admin/participants/' . self::CARA . '/status', ['isActive' => false]));
        $this->givenATicket('2026-02-01');

        $this->januaryDraw = $this->givenADraw('2026-01-07', 90.00);
        $this->februaryDraw = $this->givenADraw('2026-02-04', 100.00);
    }

    // --- B-13: who shares in what ---

    public function testSomebodyWhoLeftSharesOnlyInTheDrawsTheyPaidFor(): void
    {
        $this->settleFee(self::CARA, ['paymentStatus' => 'paid']);

        $this->distribute();

        // January across three, February across the two who are still playing
        self::assertSame([self::ANNA => 80.0, self::BEN => 80.0, self::CARA => 30.0], $this->shares());
    }

    public function testSomebodyWhoLeftWithoutPayingHasNoShare(): void
    {
        $this->distribute();

        self::assertSame([self::ANNA => 95.0, self::BEN => 95.0, self::CARA => 0.0], $this->shares());
    }

    /** The syndicate let them play for nothing; it did not take the ticket back. */
    public function testAWaivedFeeCountsAsPaid(): void
    {
        $this->settleFee(self::CARA, ['paymentStatus' => 'waived', 'note' => 'Abschied']);

        $this->distribute();

        self::assertSame([self::ANNA => 80.0, self::BEN => 80.0, self::CARA => 30.0], $this->shares());
    }

    /** Whoever still plays shares in the whole year, their open fees notwithstanding. */
    public function testAnActiveMemberSharesInEveryDraw(): void
    {
        $this->accepted($this->put('/admin/participants/' . self::CARA . '/status', ['isActive' => true]));

        $this->distribute();

        self::assertSame([self::ANNA => 63.34, self::BEN => 63.33, self::CARA => 63.33], $this->shares());
    }

    public function testTheInterimFigureFollowsTheSameRule(): void
    {
        $this->settleFee(self::CARA, ['paymentStatus' => 'paid']);

        self::assertSame(30.0, $this->shareSeenBy(self::CARA)['provisionalAmount']);
        self::assertSame(80.0, $this->shareSeenBy(self::ANNA)['provisionalAmount']);
    }

    // --- B-13: once booked, it stands ---

    public function testReopeningTheYearDoesNotAllowASecondDistribution(): void
    {
        $this->distribute();
        $before = $this->shares();
        $this->setYearStatus('closed');

        $response = $this->post("/admin/tipp-years/{$this->tippYearId}/payout", ['confirm' => true]);

        self::assertSame(409, $response->statusCode());
        self::assertSame($before, $this->shares());
        self::assertCount(1, $this->events('tipp_year.payout_distributed'));
    }

    public function testWinningsOfADistributedYearDoNotChangeOnTheirOwn(): void
    {
        $this->distribute();

        $response = $this->put("/admin/draws/{$this->januaryDraw}/winnings", ['totalAmount' => 900.00]);

        self::assertSame(409, $response->statusCode());
        self::assertSame(190.0, $this->draws->totalWinnings($this->tippYearId));
    }

    /** Databases from before that rule can hold winnings nobody distributed. */
    public function testAParticipantSeesTheTotalThatWasDistributed(): void
    {
        $this->distribute();
        $this->changeWinningsBehindTheDistribution(900.00);

        self::assertSame(190.0, $this->shareSeenBy(self::ANNA)['totalWinnings']);
    }

    /** They can hold two distributions of one year as well. */
    public function testALogWithTwoDistributionsCanStillBeReplayed(): void
    {
        $this->distribute();
        $this->setYearStatus('closed');
        $year = $this->tippYears->find($this->tippYearId);
        self::assertNotNull($year);
        $year->distribute(100.0, 1, 100.0, [['participant_id' => self::ANNA, 'amount' => 100.0]], 'admin');
        $this->tippYears->save($year);
        $before = $this->shares();

        $this->projections()->rebuild('tipp_year_read_model');

        self::assertSame($before, $this->shares());
    }

    // --- B-29: correcting it ---

    public function testACorrectionChangesTheWinningsAndEveryShareWithThem(): void
    {
        $this->distribute();

        $this->accepted($this->correct([
            'reason' => 'Quote falsch abgelesen',
            'draws' => [['drawId' => $this->februaryDraw, 'totalAmount' => 120.00]],
        ]));

        self::assertSame([self::ANNA => 105.0, self::BEN => 105.0, self::CARA => 0.0], $this->shares());
        self::assertSame(210.0, $this->draws->totalWinnings($this->tippYearId));
        self::assertSame(210.0, $this->shareSeenBy(self::ANNA)['totalWinnings']);
        self::assertSame('distributed', $this->tippYears->find($this->tippYearId)?->status()->value());
    }

    public function testTheHistoryKeepsWhatWasCorrectedAndWhy(): void
    {
        $this->distribute();
        $this->accepted($this->correct([
            'reason' => 'Quote falsch abgelesen',
            'draws' => [['drawId' => $this->februaryDraw, 'totalAmount' => 120.00]],
        ]));

        self::assertCount(1, $this->events('tipp_year.payout_distributed'), 'the first one is still there');

        $corrections = $this->events('tipp_year.payout_corrected');
        self::assertCount(1, $corrections);

        $correction = $corrections[0];
        self::assertSame('Quote falsch abgelesen', $correction['reason']);
        self::assertSame('kassenwart', $correction['booked_by']);
        self::assertSame([$this->februaryDraw], $correction['draw_ids']);
        self::assertEquals(190, $correction['previous_total_winnings']);
        self::assertEquals(210, $correction['total_winnings']);
        self::assertEquals([
            ['participant_id' => self::ANNA, 'amount' => 95],
            ['participant_id' => self::BEN, 'amount' => 95],
            ['participant_id' => self::CARA, 'amount' => 0],
        ], $correction['previous_shares']);
    }

    /** Nothing was read wrongly here - somebody paid after the fact. */
    public function testACorrectionWithoutNewWinningsWorksTheSharesOutAgain(): void
    {
        $this->distribute();
        $this->settleFee(self::CARA, ['paymentStatus' => 'paid']);

        $this->accepted($this->correct(['reason' => 'Cara hat nachgezahlt']));

        self::assertSame([self::ANNA => 80.0, self::BEN => 80.0, self::CARA => 30.0], $this->shares());
    }

    public function testADrawThatWasForgottenCanBeAdded(): void
    {
        $this->distribute();
        $forgotten = $this->accepted($this->post('/admin/draws', [
            'tippYearId' => $this->tippYearId,
            'drawDate' => '2026-02-07',
            'numbers' => [3, 12, 19, 40, 41, 42],
            'superzahl' => 4,
        ]));

        $this->accepted($this->correct([
            'reason' => 'Ziehung vergessen',
            'draws' => [[
                'drawId' => $forgotten,
                'winningClasses' => [['winningClass' => 8, 'amountPerRow' => 20.00]],
            ]],
        ]));

        self::assertSame([self::ANNA => 105.0, self::BEN => 105.0, self::CARA => 0.0], $this->shares());
    }

    public function testARebuildReachesTheCorrectedShares(): void
    {
        $this->settleFee(self::CARA, ['paymentStatus' => 'paid']);
        $this->distribute();
        $this->accepted($this->correct([
            'reason' => 'Quote falsch abgelesen',
            'draws' => [['drawId' => $this->januaryDraw, 'totalAmount' => 30.00]],
        ]));
        $before = $this->payoutRows();

        $this->projections()->rebuild('tipp_year_read_model');

        self::assertSame([self::ANNA => 60.0, self::BEN => 60.0, self::CARA => 10.0], $this->shares());
        self::assertSame($before, $this->payoutRows());
    }

    public function testACorrectionNeedsAReason(): void
    {
        $this->distribute();
        $draws = [['drawId' => $this->februaryDraw, 'totalAmount' => 120.00]];

        self::assertSame(400, $this->correct(['draws' => $draws])->statusCode(), 'none at all');
        self::assertGreaterThanOrEqual(400, $this->correct(['draws' => $draws, 'reason' => '  '])->statusCode());
        self::assertSame(190.0, $this->draws->totalWinnings($this->tippYearId));
    }

    public function testACorrectionThatChangesNothingIsRefused(): void
    {
        $this->distribute();

        $response = $this->correct(['reason' => 'Nur mal so']);

        self::assertSame(409, $response->statusCode());
        self::assertSame([], $this->events('tipp_year.payout_corrected'));
    }

    public function testAYearThatWasNeverDistributedHasNothingToCorrect(): void
    {
        self::assertSame(409, $this->correct(['reason' => 'Zu früh'])->statusCode());
    }

    /** One wrong entry in the list and none of it is booked. */
    public function testACorrectionIsBookedAsAWholeOrNotAtAll(): void
    {
        $this->distribute();
        $before = $this->shares();
        $otherYear = $this->accepted($this->post('/admin/tipp-years', [
            'name' => 'Tippjahr 2027',
            'startDate' => '2027-01-01',
            'endDate' => '2027-12-31',
            'ticketCostPerRow' => 1.20,
        ]));
        $foreign = $this->accepted($this->post('/admin/draws', [
            'tippYearId' => $otherYear,
            'drawDate' => '2027-01-06',
            'numbers' => [3, 12, 19, 40, 41, 42],
            'superzahl' => 4,
        ]));

        $response = $this->correct([
            'reason' => 'Eine davon gehört nicht hierher',
            'draws' => [
                ['drawId' => $this->februaryDraw, 'totalAmount' => 120.00],
                ['drawId' => $foreign, 'totalAmount' => 10.00],
            ],
        ]);

        self::assertSame(409, $response->statusCode());
        self::assertSame(190.0, $this->draws->totalWinnings($this->tippYearId));
        self::assertSame($before, $this->shares());
    }

    public function testADrawListedTwiceIs400(): void
    {
        $this->distribute();

        self::assertSame(400, $this->correct([
            'reason' => 'Doppelt',
            'draws' => [
                ['drawId' => $this->februaryDraw, 'totalAmount' => 120.00],
                ['drawId' => $this->februaryDraw, 'totalAmount' => 130.00],
            ],
        ])->statusCode());
    }

    public function testOnlyAnAdministratorCorrects(): void
    {
        $this->distribute();

        self::assertSame(403, $this->send(
            'PUT',
            "/admin/tipp-years/{$this->tippYearId}/payout",
            $this->token(self::ANNA),
            ['reason' => 'Mehr für mich']
        )->statusCode());
    }

    // --- Helpers ---

    /** @param array<string, mixed> $body */
    private function post(string $uri, array $body): JsonResponse
    {
        return $this->send('POST', $uri, $this->admin, $body);
    }

    /** @param array<string, mixed> $body */
    private function put(string $uri, array $body): JsonResponse
    {
        return $this->send('PUT', $uri, $this->admin, $body);
    }

    /** @param array<string, mixed> $body */
    private function correct(array $body): JsonResponse
    {
        return $this->put("/admin/tipp-years/{$this->tippYearId}/payout", $body);
    }

    private function accepted(JsonResponse $response): int
    {
        self::assertSame(202, $response->statusCode(), json_encode($response->data(), JSON_THROW_ON_ERROR));
        $id = $response->data()['resourceId'];
        self::assertIsInt($id);

        return $id;
    }

    private function setYearStatus(string $status): void
    {
        $this->accepted($this->put("/admin/tipp-years/{$this->tippYearId}/status", ['status' => $status]));
    }

    private function givenATicket(string $periodStart): int
    {
        return $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/tickets", [
            'periodStart' => $periodStart,
            'durationWeeks' => 4,
            'drawDays' => 'both',
        ]));
    }

    private function givenADraw(string $date, float $winnings): int
    {
        $drawId = $this->accepted($this->post('/admin/draws', [
            'tippYearId' => $this->tippYearId,
            'drawDate' => $date,
            'numbers' => [3, 12, 19, 40, 41, 42],
            'superzahl' => 4,
        ]));
        $this->accepted($this->put("/admin/draws/$drawId/winnings", ['totalAmount' => $winnings]));

        return $drawId;
    }

    private function distribute(): void
    {
        $this->setYearStatus('closed');
        $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/payout", ['confirm' => true]));
    }

    /** @param array<string, mixed> $payment */
    private function settleFee(int $participantId, array $payment): void
    {
        $fee = $this->fees->findByParticipantAndTicket($participantId, $this->januaryTicket);
        self::assertNotNull($fee);
        $this->accepted($this->put("/admin/fees/{$fee->id()}/payment", $payment));
    }

    private function changeWinningsBehindTheDistribution(float $amount): void
    {
        $draw = $this->draws->find($this->januaryDraw);
        self::assertNotNull($draw);
        $draw->recordWinnings($this->januaryTicket, $amount);
        $this->draws->save($draw);
    }

    /** @return array<string, mixed> */
    private function shareSeenBy(int $participantId): array
    {
        $response = $this->send(
            'GET',
            "/participants/$participantId/payout-share?tippYearId={$this->tippYearId}",
            $this->token($participantId)
        );
        self::assertSame(200, $response->statusCode());

        return $response->data();
    }

    /** @return array<int, float> participant => booked share */
    private function shares(): array
    {
        $shares = [];
        foreach ($this->db->fetchAll('SELECT * FROM payout_share ORDER BY participant_id') as $row) {
            $shares[Row::int($row, 'participant_id')] = Row::float($row, 'amount');
        }

        return $shares;
    }

    /** @return list<array<string, mixed>> */
    private function payoutRows(): array
    {
        return $this->db->fetchAll(
            'SELECT p.*, s.* FROM payout p JOIN payout_share s ON s.payout_id = p.payout_id
             ORDER BY s.participant_id'
        );
    }

    /** @return list<array<string, mixed>> the payloads of one kind of event */
    private function events(string $type): array
    {
        return array_map(
            static fn (array $row): array => Row::json($row, 'event_data'),
            $this->db->fetchAll('SELECT event_data FROM event_store WHERE event_type = ? ORDER BY 1', [$type])
        );
    }
}
