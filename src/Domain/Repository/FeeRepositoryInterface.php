<?php

declare(strict_types=1);

namespace BettingGame\Domain\Repository;

use BettingGame\Domain\Model\Fee;

interface FeeRepositoryInterface
{
    public function find(int $id): ?Fee;

    public function save(Fee $fee): void;

    public function nextIdentity(): int;

    public function findByParticipantAndTicket(int $participantId, int $ticketId): ?Fee;

    /** @return list<Fee> */
    public function findByTicket(int $ticketId): array;

    /**
     * Every fee of the tipp year nobody has settled yet.
     *
     * @return list<Fee>
     */
    public function findOpenOf(int $tippYearId): array;

    /** The tipp year a fee belongs to, by way of its ticket. */
    public function tippYearOf(Fee $fee): ?int;

    /**
     * B-03: the participant's fees with the ticket period they belong to,
     * most recent first.
     *
     * @return list<array<string, mixed>>
     */
    public function findByParticipant(int $participantId): array;

    public function openTotalOf(int $participantId): float;

    /**
     * The whole fee ledger for the administrator's overview, filtered on
     * whatever the caller supplied.
     *
     * @return list<array<string, mixed>>
     */
    public function findFiltered(
        ?int $tippYearId = null,
        ?int $participantId = null,
        ?string $paymentStatus = null
    ): array;
}
