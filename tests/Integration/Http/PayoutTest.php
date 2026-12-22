<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Application\Command\DistributePayoutCommand;
use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Presentation\Http\JsonResponse;
use BettingGame\Support\Row;
use DateTimeImmutable;

/**
 * B-13 and B-29: who gets what out of a year, and how a mistake in it is put
 * right.
 *
 * Three members, two tickets. Cara plays January and leaves; February carries
 * only Anna and Ben. January wins 90.00 and February 100.00 - figures that
 * divide without a remainder, so a wrong share is a wrong rule and not a cent.
 * Every ticket costs each of them 9.60, and until a test says otherwise nobody
 * has paid.
 *
 * The year is a past one on purpose: a year is only distributed after its last
 * draw, and over HTTP there is no other clock than the real one.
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
            'name' => 'Tippjahr 2025',
            'startDate' => '2025-01-01',
            'endDate' => '2025-12-31',
            'ticketCostPerRow' => 1.20,
        ]));
        $periodId = $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/bet-periods", [
            'name' => '2025',
            'startDate' => '2025-01-01',
            'endDate' => '2025-12-31',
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

        $this->januaryTicket = $this->givenATicket('2025-01-01');
        $this->accepted($this->put('/admin/participants/' . self::CARA . '/status', ['isActive' => false]));
        $this->givenATicket('2025-02-01');

        $this->januaryDraw = $this->givenADraw('2025-01-08', 90.00);
        $this->februaryDraw = $this->givenADraw('2025-02-05', 100.00);
        $this->evaluateRemainingDraws($this->tippYearId);
    }

    // --- B-13: who shares in what ---

    public function testSomebodyWhoLeftSharesOnlyInTheDrawsOfTheirTickets(): void
    {
        $this->settleEveryFee();

        $this->distribute();

        // January across three, February across the two who are still playing
        self::assertSame([self::ANNA => 80.0, self::BEN => 80.0, self::CARA => 30.0], $this->shares());
    }

    /** Active or not makes no difference here: two open fees, one open fee. */
    public function testWhatSomebodyStillOwesIsTakenOffTheirShare(): void
    {
        $this->distribute();

        self::assertSame([self::ANNA => 60.8, self::BEN => 60.8, self::CARA => 20.4], $this->shares());
    }

    /** Owing something costs the amount owed, not the part in the draws. */
    public function testPayingHalfOfItTakesOffTheOtherHalf(): void
    {
        $this->settleFee(self::ANNA, ['paymentStatus' => 'paid']);

        $this->distribute();

        self::assertSame([self::ANNA => 70.4, self::BEN => 60.8, self::CARA => 20.4], $this->shares());
    }

    /** The syndicate decided not to ask for it, so there is nothing left to take. */
    public function testAWaivedFeeIsNotOwed(): void
    {
        $this->settleFee(self::CARA, ['paymentStatus' => 'waived', 'note' => 'Abschied']);

        $this->distribute();

        self::assertSame(30.0, $this->shares()[self::CARA]);
    }

    /** A distribution pays out. It does not send anybody a bill. */
    public function testAShareNeverDropsBelowZero(): void
    {
        $this->accepted($this->put("/admin/draws/{$this->januaryDraw}/winnings", ['totalAmount' => 9.00]));

        $this->distribute();

        self::assertSame(0.0, $this->shares()[self::CARA], '3.00 won, 9.60 owed');
        $cara = $this->shareSeenBy(self::CARA);
        self::assertSame(3.0, $cara['grossAmount']);
        self::assertSame(9.6, $cara['outstandingFees']);
    }

    /** Whoever still plays shares in the whole year, whatever they have paid. */
    public function testAnActiveMemberSharesInEveryDraw(): void
    {
        $this->accepted($this->put('/admin/participants/' . self::CARA . '/status', ['isActive' => true]));
        $this->settleEveryFee();

        $this->distribute();

        self::assertSame([self::ANNA => 63.34, self::BEN => 63.33, self::CARA => 63.33], $this->shares());
    }

    public function testTheParticipantSeesWhatWasTakenOffAndWhy(): void
    {
        $before = $this->shareSeenBy(self::ANNA);
        self::assertSame(60.8, $before['provisionalAmount']);
        self::assertSame(80.0, $before['grossAmount']);
        self::assertSame(19.2, $before['outstandingFees']);

        $this->distribute();

        $after = $this->shareSeenBy(self::ANNA);
        self::assertSame(60.8, $after['amount'], 'the figure does not jump');
        self::assertSame(80.0, $after['grossAmount']);
        self::assertSame(19.2, $after['outstandingFees']);
    }

    // --- B-13: what the administrator sees before booking it ---

    public function testTheOverviewNamesWhoStillOwesSomething(): void
    {
        $this->settleFee(self::CARA, ['paymentStatus' => 'paid']);

        $overview = $this->overview();

        self::assertFalse($overview['distributed']);
        self::assertTrue($overview['ready']);
        self::assertSame([], $overview['missingDraws']);
        self::assertSame(190.0, $overview['totalWinnings']);
        self::assertSame(38.4, $overview['totalWithheld']);
        self::assertSame(151.6, $overview['totalPayout']);
        self::assertSame([
            'participantId' => self::ANNA,
            'displayName' => 'Participant 7',
            'isActive' => true,
            'grossAmount' => 80.0,
            'outstandingFees' => 19.2,
            'creditedFees' => 0.0,
            'withheld' => 19.2,
            'amount' => 60.8,
        ], $overview['shares'][0]);
        self::assertFalse($overview['shares'][2]['isActive']);
        self::assertSame(0.0, $overview['shares'][2]['outstandingFees']);
    }

    // --- B-13: a distribution settles the year's fees ---

    /** Taken off the share is as good as paid: nobody is asked for it again. */
    public function testADistributionSettlesTheFeesItTookOff(): void
    {
        $this->settleFee(self::ANNA, ['paymentStatus' => 'paid']);
        $this->settleFee(self::BEN, ['paymentStatus' => 'waived', 'note' => 'Jubiläum']);

        $this->distribute();

        self::assertSame(['offset', 'paid'], $this->feeStatusesOf(self::ANNA), 'what was paid stays paid');
        self::assertSame(['offset', 'waived'], $this->feeStatusesOf(self::BEN));
        self::assertSame(['offset'], $this->feeStatusesOf(self::CARA), 'somebody inactive just the same');

        $seen = $this->send('GET', '/participants/' . self::CARA . '/fees', $this->token(self::CARA))->data();
        self::assertSame(['totalCharged' => 9.6, 'totalOpen' => 0.0, 'openCount' => 0], $seen['summary']);
    }

    public function testASettledFeeSaysWhenAndByWhom(): void
    {
        $this->distribute();

        $response = $this->send(
            'GET',
            "/admin/fees?tippYearId={$this->tippYearId}&paymentStatus=offset",
            $this->admin
        );
        $fees = $response->data()['fees'];
        self::assertIsArray($fees);
        self::assertCount(5, $fees);
        self::assertIsArray($fees[0]);
        self::assertSame('kassenwart', $fees[0]['bookedBy']);
        self::assertNotNull($fees[0]['paidAt']);
    }

    /** The share stops at zero, and so does the debt: a distribution ends the year. */
    public function testWhatTheShareDidNotCoverIsNotOwedAnyMoreEither(): void
    {
        $this->accepted($this->put("/admin/draws/{$this->januaryDraw}/winnings", ['totalAmount' => 9.00]));

        $this->distribute();

        self::assertSame(0.0, $this->shares()[self::CARA], '3.00 won, 9.60 owed');
        self::assertSame(['offset'], $this->feeStatusesOf(self::CARA));
    }

    /** They would pay an amount to have it handed straight back to them. */
    public function testASettledFeeTakesNoPayment(): void
    {
        $this->distribute();
        $feeId = $this->januaryFeeOf(self::CARA);

        foreach ([['paymentStatus' => 'paid'], ['paymentStatus' => 'waived', 'note' => 'zu spät']] as $payment) {
            $response = $this->put("/admin/fees/$feeId/payment", $payment);

            self::assertSame(409, $response->statusCode());
            self::assertIsString($response->data()['message']);
            self::assertStringContainsString('settled with the distribution', $response->data()['message']);
        }

        self::assertSame(['offset'], $this->feeStatusesOf(self::CARA));
    }

    /** Only the distribution settles a fee this way; nobody books it by hand. */
    public function testAFeeCannotBeSettledThatWayByHand(): void
    {
        $feeId = $this->januaryFeeOf(self::CARA);

        self::assertSame(400, $this->put("/admin/fees/$feeId/payment", ['paymentStatus' => 'offset'])->statusCode());
        self::assertSame(['open'], $this->feeStatusesOf(self::CARA));
    }

    public function testARefusedDistributionSettlesNothing(): void
    {
        self::assertSame(
            409,
            $this->post("/admin/tipp-years/{$this->tippYearId}/payout", ['confirm' => true])->statusCode(),
            'the year is still running'
        );

        self::assertSame(['open'], $this->feeStatusesOf(self::CARA));
    }

    public function testTheOverviewOfADistributedYearIsTheBookedOne(): void
    {
        $this->setYearStatus('closed');
        $this->accepted($this->post(
            "/admin/tipp-years/{$this->tippYearId}/payout",
            ['confirm' => true, 'note' => 'Jahresabschluss 2025']
        ));
        $this->changeWinningsBehindTheDistribution(900.00);

        $overview = $this->overview();

        self::assertTrue($overview['distributed']);
        self::assertSame('Jahresabschluss 2025', $overview['note']);
        self::assertSame('kassenwart', $overview['bookedBy']);
        self::assertSame(48.0, $overview['totalWithheld']);
        self::assertSame(60.8, $overview['shares'][0]['amount']);
    }

    public function testOnlyAnAdministratorSeesTheOverview(): void
    {
        self::assertSame(403, $this->send(
            'GET',
            "/admin/tipp-years/{$this->tippYearId}/payout",
            $this->token(self::ANNA)
        )->statusCode());
    }

    // --- B-13: not before every draw is in ---

    public function testAYearIsNotDistributedWhileADrawItPlayedIsMissing(): void
    {
        // Four more weeks on Saturdays, and none of their draws recorded
        $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/tickets", [
            'periodStart' => '2025-03-01',
            'durationWeeks' => 4,
            'drawDays' => 'saturday',
        ]));
        $this->setYearStatus('closed');

        $response = $this->post("/admin/tipp-years/{$this->tippYearId}/payout", ['confirm' => true]);

        self::assertSame(409, $response->statusCode());
        self::assertSame(
            'There are 4 draws without recorded winnings, the first on 2025-03-01',
            $response->data()['message']
        );
        self::assertSame(
            ['2025-03-01', '2025-03-08', '2025-03-15', '2025-03-22'],
            $this->overview()['missingDraws']
        );
        self::assertFalse($this->overview()['ready']);
    }

    /** Recorded is not enough - what the ticket won in it is still unknown. */
    public function testADrawWithoutWinningsCountsAsMissing(): void
    {
        $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/tickets", [
            'periodStart' => '2025-03-01',
            'durationWeeks' => 1,
            'drawDays' => 'saturday',
        ]));
        $this->accepted($this->post('/admin/draws', [
            'tippYearId' => $this->tippYearId,
            'drawDate' => '2025-03-01',
            'numbers' => [3, 12, 19, 40, 41, 42],
            'superzahl' => 4,
        ]));
        $this->setYearStatus('closed');

        self::assertSame(
            409,
            $this->post("/admin/tipp-years/{$this->tippYearId}/payout", ['confirm' => true])->statusCode()
        );
    }

    /** Nothing to wait for: no ticket played after February. */
    public function testDrawsNoTicketPlayedInDoNotHoldItUp(): void
    {
        self::assertSame([], $this->overview()['missingDraws']);
        $this->distribute();
        self::assertCount(3, $this->shares());
    }

    /**
     * All of them evaluated, and the year is still going: closed early, it
     * waits for the last draw day it covers - Wednesday, 31 December.
     */
    public function testAYearIsNotDistributedBeforeItsLastDraw(): void
    {
        $this->setYearStatus('closed');
        $command = new DistributePayoutCommand($this->tippYearId, true);

        try {
            $this->distributePayout()->handle($command, new DateTimeImmutable('2025-12-30'));
            self::fail('Distributed before the last draw');
        } catch (BusinessRuleViolationException $e) {
            self::assertStringContainsString('2025-12-31', $e->getMessage());
        }

        $this->distributePayout()->handle($command, new DateTimeImmutable('2025-12-31'));
        self::assertCount(3, $this->shares());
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
        $this->settleEveryFee();
        $this->distribute();

        $this->accepted($this->correct([
            'reason' => 'Quote falsch abgelesen',
            'draws' => [['drawId' => $this->februaryDraw, 'totalAmount' => 120.00]],
        ]));

        self::assertSame([self::ANNA => 90.0, self::BEN => 90.0, self::CARA => 30.0], $this->shares());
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
        self::assertIsArray($correction['previous_shares']);
        self::assertEquals(
            [
                'participant_id' => self::ANNA,
                'gross_amount' => 80,
                'outstanding_fees' => 19.2,
                'credited_fees' => 0,
                'amount' => 60.8,
            ],
            $correction['previous_shares'][0]
        );
    }

    /** Nothing was read wrongly here - somebody was marked inactive who was not. */
    public function testACorrectionWithoutNewWinningsWorksTheSharesOutAgain(): void
    {
        $this->distribute();
        $this->accepted($this->put('/admin/participants/' . self::CARA . '/status', ['isActive' => true]));

        $this->accepted($this->correct(['reason' => 'Cara war gar nicht ausgetreten']));

        // 63.34, 63.33 and 63.33, less what each of them owed all along
        self::assertSame([self::ANNA => 44.14, self::BEN => 44.13, self::CARA => 53.73], $this->shares());
    }

    /**
     * The mistake behind a deduction: the money was there in time, and nobody
     * had booked it.
     */
    public function testAPaymentNobodyBookedComesInWithTheCorrection(): void
    {
        $this->distribute();
        $feeId = $this->januaryFeeOf(self::CARA);

        $this->accepted($this->correct([
            'reason' => 'Cara hatte im Januar bar bezahlt',
            'payments' => [['feeId' => $feeId, 'paidAt' => '2025-01-15']],
        ]));

        self::assertSame([self::ANNA => 60.8, self::BEN => 60.8, self::CARA => 30.0], $this->shares());
        self::assertSame(['paid'], $this->feeStatusesOf(self::CARA));
        self::assertSame('2025-01-15', $this->fees->find($feeId)?->paidAt()?->format('Y-m-d'));
        self::assertSame(['offset', 'offset'], $this->feeStatusesOf(self::ANNA), 'the others are not touched');
        self::assertSame([$feeId], $this->events('tipp_year.payout_corrected')[0]['fee_ids']);
    }

    /** After it there is nothing left to pay, so such a date is a slip. */
    public function testAPaymentFromAfterTheDistributionIsRefused(): void
    {
        $this->distribute();
        $tooLate = (new DateTimeImmutable('+2 days'))->format('Y-m-d');

        $response = $this->correct([
            'reason' => 'Cara hat nachgezahlt',
            'payments' => [['feeId' => $this->januaryFeeOf(self::CARA), 'paidAt' => $tooLate]],
        ]);

        self::assertSame(409, $response->statusCode());
        self::assertSame(['offset'], $this->feeStatusesOf(self::CARA));
        self::assertSame(20.4, $this->shares()[self::CARA]);
    }

    public function testOnlyAFeeThatWasTakenOffCanBeCorrectedToPaid(): void
    {
        $this->settleFee(self::ANNA, ['paymentStatus' => 'paid']);
        $this->distribute();

        self::assertSame(409, $this->correct([
            'reason' => 'War schon gebucht',
            'payments' => [['feeId' => $this->januaryFeeOf(self::ANNA), 'paidAt' => '2025-01-15']],
        ])->statusCode());
    }

    public function testAPaymentHasToBelongToTheYear(): void
    {
        $this->distribute();
        $feeId = $this->januaryFeeOf(self::CARA);
        $other = $this->accepted($this->post('/admin/tipp-years', [
            'name' => 'Tippjahr 2024',
            'startDate' => '2024-01-01',
            'endDate' => '2024-12-31',
            'ticketCostPerRow' => 1.20,
        ]));
        $this->db->execute('UPDATE ticket SET tipp_year_id = ? WHERE ticket_id = ?', [$other, $this->januaryTicket]);

        $response = $this->correct([
            'reason' => 'Falsches Jahr',
            'payments' => [['feeId' => $feeId, 'paidAt' => '2025-01-15']],
        ]);

        self::assertSame(409, $response->statusCode());
        self::assertSame("Fee $feeId does not belong to tipp year {$this->tippYearId}", $response->data()['message']);
    }

    public function testAMalformedPaymentIs400(): void
    {
        $this->distribute();
        $feeId = $this->januaryFeeOf(self::CARA);
        $payment = ['feeId' => $feeId, 'paidAt' => '2025-01-15'];

        foreach ([[['feeId' => $feeId]], [['paidAt' => '2025-01-15']], ['x'], 'x', [$payment, $payment]] as $payments) {
            self::assertSame(400, $this->correct(['reason' => 'Bar', 'payments' => $payments])->statusCode());
        }

        self::assertSame(['offset'], $this->feeStatusesOf(self::CARA));
    }

    public function testTheWinningsOfACorrectionCanBeGivenPerClass(): void
    {
        $this->settleEveryFee();
        $this->distribute();

        // Anna's row has three of them, class 8 - and hers is the only one
        $this->accepted($this->correct([
            'reason' => 'Quote statt Summe',
            'draws' => [[
                'drawId' => $this->februaryDraw,
                'winningClasses' => [['winningClass' => 8, 'amountPerRow' => 20.00]],
            ]],
        ]));

        self::assertSame([self::ANNA => 40.0, self::BEN => 40.0, self::CARA => 30.0], $this->shares());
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

        // 60.00, 60.00 and 10.00, less the 19.20 two of them had not paid
        self::assertSame([self::ANNA => 40.8, self::BEN => 40.8, self::CARA => 10.0], $this->shares());
        self::assertSame($before, $this->payoutRows());
    }

    /** The log is immutable, and older corrections say nothing about fees. */
    public function testACorrectionFromBeforeFeesWereSettledCanStillBeReplayed(): void
    {
        $this->distribute();
        $this->accepted($this->correct([
            'reason' => 'Quote falsch abgelesen',
            'draws' => [['drawId' => $this->februaryDraw, 'totalAmount' => 120.00]],
        ]));
        $this->db->execute(
            "UPDATE event_store SET event_data = JSON_REMOVE(event_data, '$.fee_ids')
             WHERE event_type = 'tipp_year.payout_corrected'"
        );
        $before = $this->shares();

        $this->projections()->rebuild('tipp_year_read_model');

        self::assertSame($before, $this->shares());
        self::assertSame(['offset'], $this->feeStatusesOf(self::CARA));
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
            'name' => 'Tippjahr 2024',
            'startDate' => '2024-01-01',
            'endDate' => '2024-12-31',
            'ticketCostPerRow' => 1.20,
        ]));
        $foreign = $this->accepted($this->post('/admin/draws', [
            'tippYearId' => $otherYear,
            'drawDate' => '2024-01-03',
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

    /** @return array<string, mixed> */
    private function overview(): array
    {
        $response = $this->send('GET', "/admin/tipp-years/{$this->tippYearId}/payout", $this->admin);
        self::assertSame(200, $response->statusCode(), json_encode($response->data(), JSON_THROW_ON_ERROR));

        return $response->data();
    }

    private function settleEveryFee(): void
    {
        foreach ($this->db->fetchAll("SELECT fee_id FROM fee WHERE payment_status = 'open'") as $fee) {
            $this->accepted($this->put(
                '/admin/fees/' . Row::int($fee, 'fee_id') . '/payment',
                ['paymentStatus' => 'paid']
            ));
        }
    }

    /**
     * The January fee, the one all three of them have.
     *
     * @param array<string, mixed> $payment
     */
    private function settleFee(int $participantId, array $payment): void
    {
        $this->accepted($this->put("/admin/fees/{$this->januaryFeeOf($participantId)}/payment", $payment));
    }

    private function januaryFeeOf(int $participantId): int
    {
        $fee = $this->fees->findByParticipantAndTicket($participantId, $this->januaryTicket);
        self::assertNotNull($fee);

        return $fee->id();
    }

    /** @return list<string> the most recent ticket first */
    private function feeStatusesOf(int $participantId): array
    {
        return array_map(
            static fn (array $fee): string => Row::string($fee, 'payment_status'),
            $this->fees->findByParticipant($participantId)
        );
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
