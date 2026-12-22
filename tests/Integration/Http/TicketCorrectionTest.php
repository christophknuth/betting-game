<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Domain\ValueObject\DrawSchedule;
use BettingGame\Presentation\Http\JsonResponse;
use BettingGame\Support\Row;
use DateTimeImmutable;

/**
 * B-31: a ticket that was entered wrongly, put right.
 *
 * Two members, one ticket: four weeks from 1 January 2025 on both draw days,
 * handed in without a Superzahl. Eight draws for two rows at 1.20 plus 1.00
 * Bearbeitungsentgelt come to 20.20, 10.10 for each of them.
 *
 * What is worth testing hangs off the ticket: the hits of every draw it played
 * in, the winnings booked for them, and what everybody on it was charged.
 *
 * A past year, because one of the tests distributes it.
 */
final class TicketCorrectionTest extends HttpTestCase
{
    private const ANNA = 7;
    private const BEN = 8;

    /** As handed in - a correction states all of it, not what changed. */
    private const TICKET = ['periodStart' => '2025-01-01', 'durationWeeks' => 4, 'drawDays' => 'both'];

    private string $admin;
    private int $tippYearId;
    private int $ticketId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->token(1, ['admin'], 'kassenwart');

        $this->tippYearId = $this->accepted($this->post('/admin/tipp-years', [
            'name' => 'Tippjahr 2025',
            'startDate' => '2025-01-01',
            'endDate' => '2025-12-31',
            'ticketCostPerRow' => 1.20,
            'processingFeeSingleWeek' => 0.60,
            'processingFeeMultiWeek' => 1.00,
        ]));
        $periodId = $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/bet-periods", [
            'name' => '2025',
            'startDate' => '2025-01-01',
            'endDate' => '2025-12-31',
        ]));

        foreach ([self::ANNA => [3, 12, 19, 27, 33, 45], self::BEN => [1, 2, 4, 5, 6, 7]] as $id => $numbers) {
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
        $this->ticketId = $this->givenATicket(self::TICKET);
    }

    // --- Superzahl and Losnummer ---

    public function testAForgottenSuperzahlCanBeAdded(): void
    {
        $this->accepted($this->correct(['superzahl' => 4]));

        self::assertSame(4, $this->ticket()['superzahl']);
    }

    /** B-26 holds for the correction as it does for the entry. */
    public function testTheSuperzahlFollowsFromTheLosnummer(): void
    {
        $this->accepted($this->correct(['lotteryReference' => '1234567']));

        self::assertSame('1234567', $this->ticket()['lotteryReference']);
        self::assertSame(7, $this->ticket()['superzahl']);
        self::assertSame(409, $this->correct(['lotteryReference' => '1234567', 'superzahl' => 3])->statusCode());
    }

    public function testAddingItLeavesCostAndFeesAlone(): void
    {
        $this->pay(self::ANNA);

        $response = $this->correct(['superzahl' => 4]);

        self::assertSame(0, $this->detailsOf($response)['changedFees']);
        self::assertSame(20.2, $this->ticket()['totalCost']);
        self::assertSame('paid', $this->feeOf(self::ANNA)['paymentStatus']);
        self::assertSame([], $this->events('fee.corrected'));
    }

    public function testTheHitsOfADrawFollowTheNewSuperzahl(): void
    {
        // Four of Anna's six
        $drawId = $this->givenADraw('2025-01-08', [3, 12, 19, 27, 40, 41], 4);
        self::assertSame(6, $this->winningClassOf($drawId, self::ANNA));

        $this->accepted($this->correct(['superzahl' => 4]));

        self::assertSame(5, $this->winningClassOf($drawId, self::ANNA));
    }

    // --- Winnings already booked ---

    public function testBookedWinningsStayAndAreNamedForChecking(): void
    {
        $drawId = $this->givenADraw('2025-01-08', [3, 12, 19, 27, 40, 41], 4, 50.00);
        $this->givenADraw('2025-01-11', [44, 45, 46, 47, 48, 49], 1, 0.0);

        $response = $this->correct(['superzahl' => 4]);

        self::assertSame(202, $response->statusCode());
        self::assertSame(
            [['drawId' => $drawId, 'drawDate' => '2025-01-08']],
            $this->detailsOf($response)['drawsToCheck'],
            'the other draw won nothing before and nothing after'
        );
        self::assertSame(5, $this->winningClassOf($drawId, self::ANNA));
        self::assertSame(50.0, $this->draw($drawId)['totalAmount']);
    }

    /** Money for a draw the ticket never played could not be booked anywhere else. */
    public function testADrawWithWinningsCannotFallOutOfTheTicket(): void
    {
        $drawId = $this->givenADraw('2025-01-22', [3, 12, 19, 27, 40, 41], 4, 50.00);

        $response = $this->correct(['durationWeeks' => 2]);

        self::assertSame(409, $response->statusCode());
        self::assertSame(
            'Für die Ziehung vom 2025-01-22 ist ein Gewinn von 50.00 gebucht, und der korrigierte '
            . 'Schein nimmt nicht an ihr teil. Trage dort zuerst 0,00 ein.',
            $response->data()['message']
        );
        self::assertSame(4, $this->ticket()['durationWeeks'], 'and nothing of it was written');
        self::assertSame(10.1, $this->feeOf(self::ANNA)['amount']);

        $this->accepted($this->put("/admin/draws/$drawId/winnings", ['totalAmount' => 0.00]));

        self::assertSame(
            [['drawId' => $drawId, 'drawDate' => '2025-01-22']],
            $this->detailsOf($this->correct(['durationWeeks' => 2]))['drawsToCheck']
        );
    }

    // --- The numbers on the slip ---

    public function testAMistypedRowIsCorrectedOnTheTicketAlone(): void
    {
        $drawId = $this->givenADraw('2025-01-08', [3, 12, 19, 27, 40, 41], 4);
        $rows = $this->rowsOf($this->ticket());
        self::assertSame([3, 12, 19, 27, 33, 45], $rows[self::ANNA]['numbers']);

        $this->accepted($this->correct([
            'rows' => [['betRowId' => $rows[self::ANNA]['betRowId'], 'numbers' => [3, 12, 19, 27, 40, 45]]],
        ]));

        $rows = $this->rowsOf($this->ticket());
        self::assertSame([3, 12, 19, 27, 40, 45], $rows[self::ANNA]['numbers']);
        self::assertSame([1, 2, 4, 5, 6, 7], $rows[self::BEN]['numbers']);
        self::assertSame(4, $this->winningClassOf($drawId, self::ANNA), 'five hits now');

        $betRow = $this->db->fetchOne('SELECT numbers FROM bet_row WHERE participant_id = ?', [self::ANNA]);
        self::assertNotNull($betRow);
        self::assertSame([3, 12, 19, 27, 33, 45], Row::json($betRow, 'numbers'), 'what goes on the next one is B-06');
    }

    public function testARowThatIsNotOnTheTicketIsRefused(): void
    {
        self::assertSame(
            400,
            $this->correct(['rows' => [['betRowId' => 999, 'numbers' => [1, 2, 3, 4, 5, 6]]]])->statusCode()
        );
    }

    // --- Laufzeit, draw days, cost and fees ---

    public function testAShorterLaufzeitIsBilledAsOne(): void
    {
        $response = $this->correct(['durationWeeks' => 1]);

        self::assertSame(2, $this->detailsOf($response)['changedFees']);

        $ticket = $this->ticket();
        self::assertSame('2025-01-07', $ticket['periodEnd']);
        self::assertSame(2, $ticket['drawCount']);
        self::assertSame(0.6, $ticket['processingFee'], 'one week has a rate of its own');
        self::assertSame(5.4, $ticket['totalCost']);

        $fee = $this->feeOf(self::ANNA);
        self::assertSame(2.7, $fee['amount']);
        self::assertSame('2025-01-07', $fee['dueDate']);
        self::assertSame('open', $fee['paymentStatus']);
    }

    /** Only the difference is owed: 12.50 less the 10.10 that are in. */
    public function testWhoHasPaidOwesTheDifferenceWhereItBecomesDearer(): void
    {
        $this->pay(self::ANNA);

        $this->accepted($this->correct(['durationWeeks' => 5]));

        $fee = $this->feeOf(self::ANNA);
        self::assertSame(12.5, $fee['amount']);
        self::assertSame('open', $fee['paymentStatus']);
        self::assertSame(10.1, $fee['paidAmount']);
        self::assertSame(2.4, $fee['openAmount']);

        $own = $this->send('GET', '/participants/7/fees', $this->token(self::ANNA))->data()['summary'];
        self::assertSame(['totalCharged' => 12.5, 'totalOpen' => 2.4, 'openCount' => 1], $own);

        $this->pay(self::ANNA);

        $fee = $this->feeOf(self::ANNA);
        self::assertSame('paid', $fee['paymentStatus']);
        self::assertSame(12.5, $fee['paidAmount']);
        self::assertSame(0.0, $fee['openAmount']);
    }

    /** And back again: a correction of a correction leaves nothing behind. */
    public function testAFeeThatIsCoveredAgainIsPaid(): void
    {
        $this->pay(self::ANNA);
        $this->accepted($this->correct(['durationWeeks' => 5]));

        $this->accepted($this->correct([]));

        $fee = $this->feeOf(self::ANNA);
        self::assertSame('paid', $fee['paymentStatus']);
        self::assertSame(0.0, $fee['openAmount']);
        self::assertSame(0.0, $fee['creditAmount']);
    }

    public function testAWaivedFeeStaysWaived(): void
    {
        $this->accepted($this->put(
            "/admin/fees/{$this->feeIdOf(self::ANNA)}/payment",
            ['paymentStatus' => 'waived', 'note' => 'Abschied']
        ));

        $this->accepted($this->correct(['durationWeeks' => 5]));

        self::assertSame('waived', $this->feeOf(self::ANNA)['paymentStatus']);
        self::assertSame(0.0, $this->feeOf(self::ANNA)['openAmount']);
    }

    /** Anna paid 10.10 for what costs 2.70: she gets the 7.40 with her share. */
    public function testWhatWasPaidTooMuchIsCreditedWithTheDistribution(): void
    {
        $this->pay(self::ANNA);
        $this->accepted($this->correct(['durationWeeks' => 1]));

        $fee = $this->feeOf(self::ANNA);
        self::assertSame('paid', $fee['paymentStatus']);
        self::assertSame(7.4, $fee['creditAmount']);

        $this->givenADraw('2025-01-04', [3, 12, 19, 27, 40, 41], 4, 100.00);
        $this->evaluateRemainingDraws($this->tippYearId);

        $expected = [
            self::ANNA => ['grossAmount' => 50.0, 'outstandingFees' => 0.0, 'creditedFees' => 7.4, 'amount' => 57.4],
            self::BEN => ['grossAmount' => 50.0, 'outstandingFees' => 2.7, 'creditedFees' => 0.0, 'amount' => 47.3],
        ];
        self::assertSame($expected, $this->shares());
        self::assertSame(7.4, $this->shareSeenBy(self::ANNA)['creditedFees']);
        self::assertSame(57.4, $this->shareSeenBy(self::ANNA)['provisionalAmount']);

        $this->setYearStatus('closed');
        $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/payout", ['confirm' => true]));

        self::assertSame($expected, $this->shares());
        self::assertSame(57.4, $this->shareSeenBy(self::ANNA)['amount']);

        $overview = $this->send('GET', "/admin/tipp-years/{$this->tippYearId}/payout", $this->admin)->data();
        self::assertSame(2.7, $overview['totalWithheld']);
        self::assertSame(7.4, $overview['totalCredited']);
        self::assertSame(104.7, $overview['totalPayout']);

        $this->assertRebuildChangesNothing();
    }

    // --- Which draws it plays ---

    public function testOtherDrawDaysTakeItOutOfADrawAndPutItIntoAnother(): void
    {
        $this->accepted($this->correct(['drawDays' => 'wednesday']));
        $wednesday = $this->givenADraw('2025-01-08', [3, 12, 19, 27, 40, 41], 4);
        $saturday = $this->givenADraw('2025-01-11', [3, 12, 19, 27, 40, 41], 4);
        self::assertSame(6, $this->winningClassOf($wednesday, self::ANNA));
        self::assertNull($this->draw($saturday));

        $this->accepted($this->correct(['drawDays' => 'saturday']));

        self::assertNull($this->draw($wednesday));
        self::assertSame(
            [],
            $this->db->fetchAll('SELECT * FROM ticket_row_match WHERE draw_id = ?', [$wednesday])
        );
        self::assertSame(6, $this->winningClassOf($saturday, self::ANNA));
    }

    /**
     * The rule exists twice: as a condition for the database, which picks among
     * many tickets, and on the ticket itself, which is asked while it is being
     * corrected. Both have to give the same answer on every day.
     */
    public function testATicketAndTheDatabaseAgreeOnTheDrawsItPlays(): void
    {
        foreach (['wednesday', 'saturday', 'both'] as $drawDays) {
            $this->db->execute('UPDATE ticket SET draw_days = ?', [$drawDays]);
            $ticket = $this->tickets->find($this->ticketId);
            self::assertNotNull($ticket);

            $day = new DateTimeImmutable('2025-01-01');
            for ($i = 0; $i < 35; $i++, $day = $day->modify('+1 day')) {
                if (DrawSchedule::isDrawDay($day)) {
                    self::assertSame(
                        $this->tickets->findCovering($this->tippYearId, $day) !== null,
                        $ticket->plays($day),
                        $drawDays . ' on ' . $day->format('Y-m-d')
                    );
                }
            }
        }
    }

    // --- What is refused ---

    public function testTheCorrectedTicketHasToStayInsideItsYear(): void
    {
        self::assertSame(409, $this->correct(['periodStart' => '2025-12-20'])->statusCode());
        self::assertSame(409, $this->correct(['periodStart' => '2024-12-28'])->statusCode());
    }

    public function testTwoTicketsStillCannotStartOnTheSameDay(): void
    {
        $this->givenATicket(['periodStart' => '2025-01-29'] + self::TICKET);

        self::assertSame(409, $this->correct(['periodStart' => '2025-01-29'])->statusCode());
    }

    public function testACorrectionThatChangesNothingIsRefused(): void
    {
        $response = $this->correct([]);

        self::assertSame(409, $response->statusCode());
        self::assertSame(
            'Der korrigierte Tippschein ist mit dem bisherigen identisch',
            $response->data()['message']
        );
    }

    /** The shares were cut from it. */
    public function testATicketOfADistributedYearIsFinal(): void
    {
        $this->evaluateRemainingDraws($this->tippYearId);
        $this->setYearStatus('closed');
        $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/payout", ['confirm' => true]));
        // B-18 can set the status back, and what was paid out is still paid out
        $this->setYearStatus('closed');

        self::assertSame(409, $this->correct(['superzahl' => 4])->statusCode());
    }

    public function testAMalformedCorrectionIs400(): void
    {
        self::assertSame(400, $this->correct(['periodStart' => '2025-02-30'])->statusCode());
        self::assertSame(400, $this->correct(['rows' => 'Anna'])->statusCode());
        self::assertSame(400, $this->correct(['rows' => [7]])->statusCode());
        self::assertSame(400, $this->correct(['rows' => [['betRowId' => 1]]])->statusCode());
    }

    public function testAnUnknownTicketIs404(): void
    {
        self::assertSame(404, $this->put('/admin/tickets/999', self::TICKET)->statusCode());
    }

    public function testOnlyAnAdministratorCorrects(): void
    {
        self::assertSame(
            403,
            $this->send(
                'PUT',
                "/admin/tickets/{$this->ticketId}",
                $this->token(self::ANNA),
                ['superzahl' => 4] + self::TICKET
            )->statusCode()
        );
    }

    /**
     * A ticket from before the Laufzeit was recorded has none to state. Its
     * period stands, and a Superzahl can still be added to it.
     */
    public function testATicketWithoutARecordedLaufzeitKeepsItsPeriod(): void
    {
        $this->db->execute('UPDATE ticket SET duration_weeks = NULL, draw_days = NULL');

        self::assertSame(202, $this->put(
            "/admin/tickets/{$this->ticketId}",
            ['periodStart' => '2025-01-01', 'superzahl' => 4]
        )->statusCode());
        self::assertSame('2025-01-28', $this->ticket()['periodEnd']);
        self::assertSame(20.2, $this->ticket()['totalCost']);

        self::assertSame(409, $this->put(
            "/admin/tickets/{$this->ticketId}",
            ['periodStart' => '2025-01-02', 'superzahl' => 4]
        )->statusCode(), 'moving it takes a Laufzeit');
    }

    // --- The history ---

    public function testARebuildReachesTheSameState(): void
    {
        $this->pay(self::ANNA);
        $this->givenADraw('2025-01-08', [3, 12, 19, 27, 40, 41], 4, 50.00);
        $this->givenADraw('2025-01-11', [1, 2, 4, 5, 40, 41], 4);

        $betRowId = $this->rowsOf($this->ticket())[self::BEN]['betRowId'];
        $this->accepted($this->correct([
            'durationWeeks' => 3,
            'superzahl' => 4,
            'rows' => [['betRowId' => $betRowId, 'numbers' => [1, 2, 4, 5, 40, 42]]],
        ]));
        $this->accepted($this->correct(['durationWeeks' => 5, 'lotteryReference' => '1234564']));

        self::assertCount(1, $this->events('ticket.submitted'), 'what was handed in first is still there');
        self::assertCount(2, $this->events('ticket.corrected'));

        $this->assertRebuildChangesNothing();
    }

    // --- Helpers ---

    private function assertRebuildChangesNothing(): void
    {
        $before = $this->readModels();

        // The participants were put in with plain SQL and have no events, so
        // the rebuild starts with what they do have.
        $this->projections()->rebuild('ticket_read_model');

        self::assertEquals($before, $this->readModels());
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function readModels(): array
    {
        return [
            'ticket' => $this->db->fetchAll('SELECT * FROM ticket ORDER BY ticket_id'),
            'ticket_row' => $this->db->fetchAll('SELECT * FROM ticket_row ORDER BY ticket_row_id'),
            'result' => $this->db->fetchAll(
                'SELECT ticket_id, draw_id, total_amount, winning_classes FROM ticket_draw_result ORDER BY draw_id'
            ),
            'match' => $this->db->fetchAll(
                'SELECT ticket_row_id, draw_id, matched_numbers, superzahl_matched, winning_class, amount
                 FROM ticket_row_match ORDER BY draw_id, ticket_row_id'
            ),
            'fee' => $this->db->fetchAll('SELECT * FROM fee ORDER BY fee_id'),
        ];
    }

    /** @param array<string, mixed> $body */
    private function post(string $uri, array $body): JsonResponse
    {
        return $this->send('POST', $uri, $this->admin, $body, ['Accept-Language' => 'de']);
    }

    /** @param array<string, mixed> $body */
    private function put(string $uri, array $body): JsonResponse
    {
        return $this->send('PUT', $uri, $this->admin, $body, ['Accept-Language' => 'de']);
    }

    /** @param array<string, mixed> $changes */
    private function correct(array $changes): JsonResponse
    {
        return $this->put("/admin/tickets/{$this->ticketId}", $changes + self::TICKET);
    }

    private function accepted(JsonResponse $response): int
    {
        self::assertSame(202, $response->statusCode(), json_encode($response->data(), JSON_THROW_ON_ERROR));

        return Row::int($response->data(), 'resourceId');
    }

    /** @return array<string, mixed> */
    private function detailsOf(JsonResponse $response): array
    {
        $this->accepted($response);
        $details = $response->data()['details'] ?? null;
        self::assertIsArray($details);

        /** @var array<string, mixed> $details */
        return $details;
    }

    private function setYearStatus(string $status): void
    {
        $this->accepted($this->put("/admin/tipp-years/{$this->tippYearId}/status", ['status' => $status]));
    }

    /** @param array<string, mixed> $ticket */
    private function givenATicket(array $ticket): int
    {
        return $this->accepted($this->post("/admin/tipp-years/{$this->tippYearId}/tickets", $ticket));
    }

    /** @param list<int> $numbers */
    private function givenADraw(string $date, array $numbers, int $superzahl, ?float $winnings = null): int
    {
        $drawId = $this->accepted($this->post('/admin/draws', [
            'tippYearId' => $this->tippYearId,
            'drawDate' => $date,
            'numbers' => $numbers,
            'superzahl' => $superzahl,
        ]));

        if ($winnings !== null) {
            $this->accepted($this->put("/admin/draws/$drawId/winnings", ['totalAmount' => $winnings]));
        }

        return $drawId;
    }

    /** @return array<string, mixed> */
    private function ticket(): array
    {
        $tickets = $this->send('GET', "/tipp-years/{$this->tippYearId}/tickets", $this->admin)->data()['tickets'];
        self::assertIsArray($tickets);

        foreach ($tickets as $ticket) {
            self::assertIsArray($ticket);

            /** @var array<string, mixed> $ticket */
            if ($ticket['ticketId'] === $this->ticketId) {
                return $ticket;
            }
        }

        self::fail('the ticket is not in the list');
    }

    /**
     * @param array<string, mixed> $ticket
     *
     * @return array<int, array<string, mixed>> participant id => row
     */
    private function rowsOf(array $ticket): array
    {
        self::assertIsArray($ticket['rows']);

        $rows = [];
        foreach ($ticket['rows'] as $row) {
            self::assertIsArray($row);

            /** @var array<string, mixed> $row */
            $rows[Row::int($row, 'participantId')] = $row;
        }

        return $rows;
    }

    /** @return array<string, mixed>|null what the draw says about the ticket that played it */
    private function draw(int $drawId): ?array
    {
        $draws = $this->send('GET', "/tipp-years/{$this->tippYearId}/draws", $this->admin)->data()['draws'];
        self::assertIsArray($draws);

        foreach ($draws as $draw) {
            self::assertIsArray($draw);

            if ($draw['drawId'] === $drawId) {
                $ticket = $draw['ticket'];
                self::assertTrue($ticket === null || is_array($ticket));

                /** @var array<string, mixed>|null $ticket */
                return $ticket;
            }
        }

        self::fail("draw $drawId is not in the list");
    }

    private function winningClassOf(int $drawId, int $participantId): ?int
    {
        $ticket = $this->draw($drawId);
        self::assertNotNull($ticket);

        return Row::nullableInt($this->rowsOf($ticket)[$participantId], 'winningClass');
    }

    private function pay(int $participantId): void
    {
        $this->accepted($this->put(
            "/admin/fees/{$this->feeIdOf($participantId)}/payment",
            ['paymentStatus' => 'paid', 'paidAt' => '2025-01-03']
        ));
    }

    private function feeIdOf(int $participantId): int
    {
        return Row::int($this->feeOf($participantId), 'feeId');
    }

    /** @return array<string, mixed> */
    private function feeOf(int $participantId): array
    {
        $fees = $this->send('GET', "/admin/fees?participantId=$participantId", $this->admin)->data()['fees'];
        self::assertIsArray($fees);
        self::assertCount(1, $fees);
        self::assertIsArray($fees[0]);

        /** @var array<string, mixed> $fee */
        $fee = $fees[0];

        return $fee;
    }

    /** @return array<string, mixed> */
    private function shareSeenBy(int $participantId): array
    {
        return $this->send(
            'GET',
            "/participants/$participantId/payout-share?tippYearId={$this->tippYearId}",
            $this->token($participantId)
        )->data();
    }

    /** @return array<int, array<string, mixed>> participant id => the figures of the overview */
    private function shares(): array
    {
        $payout = $this->send('GET', "/admin/tipp-years/{$this->tippYearId}/payout", $this->admin)->data();
        self::assertIsArray($payout['shares']);

        $shares = [];
        foreach ($payout['shares'] as $share) {
            self::assertIsArray($share);

            /** @var array<string, mixed> $share */
            $shares[Row::int($share, 'participantId')] = [
                'grossAmount' => $share['grossAmount'],
                'outstandingFees' => $share['outstandingFees'],
                'creditedFees' => $share['creditedFees'],
                'amount' => $share['amount'],
            ];
        }

        return $shares;
    }

    /** @return list<array<string, mixed>> */
    private function events(string $type): array
    {
        return $this->db->fetchAll('SELECT * FROM event_store WHERE event_type = ?', [$type]);
    }
}
