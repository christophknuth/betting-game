<?php

declare(strict_types=1);

namespace BettingGame\Tests\Integration\Http;

use BettingGame\Domain\Model\Participant;
use BettingGame\Domain\ValueObject\DisplayName;
use BettingGame\Presentation\Http\JsonResponse;

/**
 * Who did what, and which request an idempotency key belongs to.
 *
 * Both come down to the same thing: a command has an issuer and a content, and
 * neither was written down. An event could not be traced back to the command
 * behind it, and a key was honoured whoever sent it and for whatever.
 */
final class CommandTraceTest extends HttpTestCase
{
    private const YEAR = [
        'name' => 'Tippjahr 2026',
        'startDate' => '2026-01-01',
        'endDate' => '2026-12-31',
        'ticketCostPerRow' => 1.20,
    ];

    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->token(1, ['admin'], 'kassenwart');
    }

    // --- OPS-03: what caused an event ---

    public function testAnEventNamesTheCommandAndWhoIssuedIt(): void
    {
        $created = $this->post('/admin/tipp-years', self::YEAR);

        $event = $this->historyOf('tipp_year', $created)[0];

        self::assertSame($created->data()['commandId'], $event['causationId']);
        self::assertSame('kassenwart', $event['issuedBy']);
    }

    /** Submitting a ticket writes the ticket and a fee per participant. */
    public function testEveryEventOfACommandNamesTheSameOne(): void
    {
        $year = $this->post('/admin/tipp-years', self::YEAR)->data()['resourceId'];
        self::assertIsInt($year);
        $period = $this->post("/admin/tipp-years/$year/bet-periods", [
            'name' => '2026',
            'startDate' => '2026-01-01',
            'endDate' => '2026-12-31',
        ])->data()['resourceId'];
        $this->givenParticipant(7, 'Anna');
        $this->post("/admin/tipp-years/$year/members", ['participantId' => 7]);
        $this->send('PUT', '/admin/participants/7/bet-row', $this->admin, [
            'betPeriodId' => $period,
            'numbers' => [1, 2, 3, 4, 5, 6],
        ]);
        $this->send('PUT', "/admin/tipp-years/$year/status", $this->admin, ['status' => 'running']);

        $ticket = $this->post("/admin/tipp-years/$year/tickets", [
            'periodStart' => '2026-01-01',
            'durationWeeks' => 1,
            'drawDays' => 'both',
        ]);

        self::assertSame(
            [
                ['event_type' => 'ticket.submitted', 'causation_id' => $ticket->data()['commandId']],
                ['event_type' => 'fee.charged', 'causation_id' => $ticket->data()['commandId']],
            ],
            $this->db->fetchAll(
                "SELECT event_type, causation_id FROM event_store
                 WHERE event_type IN ('ticket.submitted', 'fee.charged') ORDER BY event_store_id"
            )
        );
    }

    /** What is written after a command, or without one, is not put down to it. */
    public function testAnEventOutsideACommandNamesNone(): void
    {
        $this->post('/admin/tipp-years', self::YEAR);

        $this->participants->save(Participant::create(5, null, new DisplayName('Anna'), true));

        self::assertSame(
            [['causation_id' => null]],
            $this->db->fetchAll("SELECT causation_id FROM event_store WHERE aggregate_type = 'participant'")
        );
    }

    public function testTheCommandLogNamesTheIssuer(): void
    {
        $this->post('/admin/tipp-years', self::YEAR);

        self::assertSame(
            ['issued_by' => 'kassenwart'],
            $this->db->fetchOne('SELECT issued_by FROM command_log')
        );
    }

    // --- OPS-02: a key belongs to one request of one account ---

    public function testAKeyIsNotHonouredForAnotherCommand(): void
    {
        $this->post('/admin/tipp-years', self::YEAR, 'key-1');

        $other = $this->post('/admin/participants', ['displayName' => 'Clara'], 'key-1');

        // It used to answer 202 with the tipp year, and nobody was created
        self::assertSame(409, $other->statusCode());
        self::assertArrayNotHasKey('resourceId', $other->data());
        self::assertSame([], $this->db->fetchAll('SELECT * FROM participant'));
    }

    public function testAKeyIsNotHonouredForOtherContent(): void
    {
        $this->post('/admin/tipp-years', self::YEAR, 'key-1');

        $other = $this->post('/admin/tipp-years', [
            'name' => 'Tippjahr 2027',
            'startDate' => '2027-01-01',
            'endDate' => '2027-12-31',
            'ticketCostPerRow' => 1.30,
        ], 'key-1');

        self::assertSame(409, $other->statusCode());
    }

    public function testAKeyIsNotHonouredForAnotherAccount(): void
    {
        $body = ['displayName' => 'Clara'];
        $headers = ['Idempotency-Key' => 'key-1'];

        $first = $this->send('POST', '/registrations', $this->accountToken('first'), $body, $headers);
        self::assertSame(202, $first->statusCode());

        $second = $this->send('POST', '/registrations', $this->accountToken('second'), $body, $headers);

        self::assertSame(409, $second->statusCode());
        self::assertArrayNotHasKey('resourceId', $second->data(), 'not the other one\'s answer');
    }

    /** @param array<string, mixed> $body */
    private function post(string $uri, array $body, ?string $key = null): JsonResponse
    {
        return $this->send('POST', $uri, $this->admin, $body, $key === null ? [] : ['Idempotency-Key' => $key]);
    }

    /** @return list<array<string, mixed>> */
    private function historyOf(string $type, JsonResponse $created): array
    {
        $id = $created->data()['resourceId'];
        self::assertIsInt($id);

        /** @var list<array<string, mixed>> $events */
        $events = $this->send('GET', "/admin/audit/$type/$id", $this->admin)->data()['events'];

        return $events;
    }
}
