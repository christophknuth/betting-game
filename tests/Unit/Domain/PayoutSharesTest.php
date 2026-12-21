<?php

declare(strict_types=1);

namespace BettingGame\Tests\Unit\Domain;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\ValueObject\PayoutShares;
use PHPUnit\Framework\TestCase;

final class PayoutSharesTest extends TestCase
{
    /**
     * @param list<int> $settledTicketIds
     *
     * @return array{participantId: int, active: bool, settledTicketIds: list<int>}
     */
    private static function member(int $id, bool $active = true, array $settledTicketIds = []): array
    {
        return ['participantId' => $id, 'active' => $active, 'settledTicketIds' => $settledTicketIds];
    }

    /** @return list<float> */
    private static function amounts(PayoutShares $shares): array
    {
        return array_column($shares->shares(), 'amount');
    }

    public function testWhereEverybodyStillPlaysItIsThePlainEvenSplit(): void
    {
        // Three tickets, and still one remainder on the first share - not one
        // for each of them.
        $shares = PayoutShares::of(
            [1 => 50.0, 2 => 25.0, 3 => 25.0],
            [self::member(7), self::member(8), self::member(9)]
        );

        self::assertSame([33.34, 33.33, 33.33], self::amounts($shares));
        self::assertSame(100.0, $shares->total());
        self::assertSame(33.33, $shares->fullShare());
    }

    public function testSomebodyInactiveSharesInTheTicketsTheySettled(): void
    {
        $shares = PayoutShares::of(
            [1 => 90.0, 2 => 100.0],
            [self::member(7), self::member(8), self::member(9, false, [1])]
        );

        self::assertSame([80.0, 80.0, 30.0], self::amounts($shares));
        self::assertSame(80.0, $shares->fullShare(), 'the share of somebody who played the whole year');
    }

    public function testTheSharesAlwaysAddUpToTheTotal(): void
    {
        $shares = PayoutShares::of(
            [1 => 100.0, 2 => 0.01, 3 => 77.77, 4 => 10.0],
            [self::member(1), self::member(2, false, [1, 3]), self::member(3, false, [3]), self::member(4)]
        );

        self::assertSame(187.78, $shares->total());
        self::assertSame(18778, (int) round(array_sum(self::amounts($shares)) * 100));
    }

    public function testAMemberWithoutAShareIsListedWithZero(): void
    {
        $shares = PayoutShares::of([1 => 10.0], [self::member(7), self::member(8, false)]);

        self::assertSame(2, $shares->count());
        self::assertSame(0.0, $shares->amountFor(8), 'a member who gets nothing');
        self::assertNull($shares->amountFor(99), 'not a member at all');
    }

    public function testAYearThatWonNothingSharesOutNothing(): void
    {
        $shares = PayoutShares::of([1 => 0.0], [self::member(7), self::member(8, false)]);

        self::assertSame([0.0, 0.0], self::amounts($shares));
    }

    public function testWinningsNobodyIsEntitledToAreNotQuietlyDropped(): void
    {
        $this->expectException(BusinessRuleViolationException::class);
        $this->expectExceptionMessage('Nobody is entitled to the winnings of ticket 2');

        PayoutShares::of([1 => 10.0, 2 => 10.0], [self::member(7, false, [1])]);
    }
}
