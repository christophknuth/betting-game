<?php

declare(strict_types=1);

namespace BettingGame\Tests\Unit\Domain;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\ValueObject\PayoutShares;
use PHPUnit\Framework\TestCase;

final class PayoutSharesTest extends TestCase
{
    /**
     * @param list<int> $ticketIds
     *
     * @return array{participantId: int, active: bool, ticketIds: list<int>, outstandingFees: float,
     *     creditedFees: float}
     */
    private static function member(
        int $id,
        bool $active = true,
        array $ticketIds = [],
        float $owes = 0.0,
        float $credit = 0.0
    ): array {
        return [
            'participantId' => $id,
            'active' => $active,
            'ticketIds' => $ticketIds,
            'outstandingFees' => $owes,
            'creditedFees' => $credit,
        ];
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

    public function testSomebodyInactiveSharesInTheTicketsTheyWereOn(): void
    {
        $shares = PayoutShares::of(
            [1 => 90.0, 2 => 100.0],
            [self::member(7), self::member(8), self::member(9, false, [1])]
        );

        self::assertSame([80.0, 80.0, 30.0], self::amounts($shares));
        self::assertSame(80.0, $shares->fullShare(), 'the share of somebody who played the whole year');
    }

    public function testOpenFeesComeOffTheShareOfWhoeverOwesThem(): void
    {
        $shares = PayoutShares::of(
            [1 => 90.0, 2 => 100.0],
            [self::member(7), self::member(8, true, [1, 2], 19.2), self::member(9, false, [1], 9.6)]
        );

        self::assertSame([80.0, 60.8, 20.4], self::amounts($shares), 'nobody else gets more for it');
        self::assertSame([80.0, 80.0, 30.0], array_column($shares->shares(), 'gross_amount'));
        self::assertSame(190.0, $shares->total());
        self::assertSame(80.0, $shares->fullShare());
    }

    public function testWhoOwesMoreThanTheyWonGetsNothingAndIsNotBilled(): void
    {
        $shares = PayoutShares::of([1 => 10.0], [self::member(7), self::member(8, true, [1], 9.6)]);

        self::assertSame([5.0, 0.0], self::amounts($shares));
        self::assertSame(9.6, $shares->shareOf(8)['outstanding_fees'] ?? null, 'all of it is still named');
    }

    public function testWhatWasPaidTooMuchIsAddedToTheShare(): void
    {
        $shares = PayoutShares::of([1 => 100.0], [self::member(7, credit: 7.4), self::member(8)]);

        self::assertSame([57.4, 50.0], self::amounts($shares), 'and nobody else gets less for it');
        self::assertSame([50.0, 50.0], array_column($shares->shares(), 'gross_amount'));
        self::assertSame(100.0, $shares->total(), 'it was never won');
    }

    public function testACreditAndADebtCancelEachOtherOut(): void
    {
        $shares = PayoutShares::of(
            [1 => 10.0],
            [self::member(7, owes: 9.6, credit: 7.4), self::member(8, owes: 20.0, credit: 7.4)]
        );

        self::assertSame([2.8, 0.0], self::amounts($shares));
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
        self::assertSame(0.0, $shares->shareOf(8)['amount'] ?? null, 'a member who gets nothing');
        self::assertNull($shares->shareOf(99), 'not a member at all');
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
