<?php

declare(strict_types=1);

namespace BettingGame\Domain\Repository;

use BettingGame\Domain\ValueObject\DateRange;
use DateTimeImmutable;

/**
 * B-32: what has been asked for, and the quotes that came back.
 *
 * Beside the event log on purpose. Quotes are what somebody else published and
 * not a fact about the syndicate; they become one when an administrator
 * confirms them, and that is B-09 with an event of its own. A rebuild of the
 * read models leaves them alone.
 */
interface DrawImportRepositoryInterface
{
    public const NUMBERS = 'numbers';
    public const QUOTES = 'quotes';

    public function wasAsked(string $kind, DateTimeImmutable $drawDate): bool;

    /**
     * Writes down that a draw is being asked about, *before* it is.
     *
     * False when somebody already has: each draw is asked about once, however
     * many runs there are and however the first one ended.
     */
    public function claim(string $kind, DateTimeImmutable $drawDate): bool;

    /** @param string|null $failure why nothing came of it, null when it was imported */
    public function finish(string $kind, DateTimeImmutable $drawDate, ?string $failure): void;

    /** @param array<int, float> $amounts winning class => what one row was paid */
    public function saveQuotes(DateTimeImmutable $drawDate, array $amounts): void;

    /**
     * @return list<array{drawDate: string, fetchedAt: DateTimeImmutable, amounts: array<int, float>}>
     */
    public function quotesWithin(DateRange $range): array;
}
