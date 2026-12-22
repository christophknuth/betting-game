<?php

declare(strict_types=1);

namespace BettingGame\Domain\Repository;

use BettingGame\Domain\Model\TippYear;
use BettingGame\Domain\ValueObject\DateRange;
use BettingGame\Domain\ValueObject\PayoutShares;
use DateTimeImmutable;

/**
 * The tipp year aggregate plus the read models its own stream feeds:
 * memberships and the annual distribution.
 *
 * @phpstan-import-type Share from PayoutShares
 * @phpstan-import-type Member from PayoutShares
 */
interface TippYearRepositoryInterface
{
    public function find(int $id): ?TippYear;

    public function save(TippYear $tippYear): void;

    public function nextIdentity(): int;

    /**
     * The year a given day falls into. Years must not overlap for this to be
     * unambiguous; the administrator is responsible for that.
     */
    public function findCovering(DateTimeImmutable $date): ?TippYear;

    public function findRunning(): ?TippYear;

    /**
     * B-20: the planned year whose turn it is, because the one it follows is
     * over - the earliest, should there ever be several.
     */
    public function findWaitingSuccessor(DateTimeImmutable $today): ?TippYear;

    /**
     * The ranges a new tipp year has to be checked against.
     *
     * @return list<DateRange>
     */
    public function existingRanges(?int $excludeId = null): array;

    /**
     * Tipp years with their member, ticket and draw counts and the winnings so
     * far - the counts come from the same query to keep a list from turning
     * into one round trip per year.
     *
     * @return list<array<string, mixed>>
     */
    public function findAll(?string $status = null): array;

    /** @return list<int> */
    public function memberIds(int $tippYearId): array;

    public function isMember(int $tippYearId, int $participantId): bool;

    /**
     * Whether this year's results are the participant's to see.
     *
     * Any membership counts, an ended one included: whoever played a year may
     * still look up how it went. It is the same list B-02 shows them, which is
     * where the interface takes the years from.
     */
    public function hasPlayed(int $tippYearId, int $participantId): bool;

    /**
     * B-02: the participant's memberships, newest year first.
     *
     * @return list<array<string, mixed>>
     */
    public function membershipsOf(int $participantId): array;

    /**
     * B-04: the participant's share of a year's distribution, or null while the
     * year has not been distributed yet.
     *
     * @return array<string, mixed>|null
     */
    public function payoutShareOf(int $tippYearId, int $participantId): ?array;

    /** @return array<string, mixed>|null */
    public function findPayout(int $tippYearId): ?array;

    /**
     * B-29: every share of the booked distribution, in the members' order.
     *
     * @return list<Share>
     */
    public function payoutSharesOf(int $tippYearId): array;

    /**
     * B-13: what PayoutShares has to know about each member - whether they
     * still play, which tickets of the year they were on, and what they still
     * owe for them. A waived fee is not owed.
     *
     * @return list<Member>
     */
    public function payoutMembers(int $tippYearId): array;
}
