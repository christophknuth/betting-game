<?php

declare(strict_types=1);

namespace BettingGame\Tests\Unit\Application;

use BettingGame\Application\Import\ImportSchedule;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * B-32: the numbers at half past eight on the day of the draw, the quotes at
 * noon the day after - on a German clock, asked in UTC as the containers do.
 */
final class ImportScheduleTest extends TestCase
{
    #[DataProvider('numbersProvider')]
    public function testTheNumbersAreDueOnTheEveningOfTheDraw(string $utc, string $expected): void
    {
        self::assertSame(
            $expected,
            (new ImportSchedule())->numbersDue(new DateTimeImmutable($utc))->format('Y-m-d')
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function numbersProvider(): array
    {
        return [
            'winter, a minute early' => ['2026-12-23T19:29:59+00:00', '2026-12-19'],
            'winter, on the dot' => ['2026-12-23T19:30:00+00:00', '2026-12-23'],
            'summer, a minute early' => ['2026-07-22T18:29:59+00:00', '2026-07-18'],
            'summer, on the dot' => ['2026-07-22T18:30:00+00:00', '2026-07-22'],
            'the day after' => ['2026-12-24T10:00:00+00:00', '2026-12-23'],
            'past midnight in Germany, not yet in UTC' => ['2026-12-23T23:30:00+00:00', '2026-12-23'],
            'the evening the clocks went back' => ['2026-10-24T18:30:00+00:00', '2026-10-24'],
        ];
    }

    #[DataProvider('quotesProvider')]
    public function testTheQuotesAreDueAtNoonTheDayAfter(string $utc, string $expected): void
    {
        self::assertSame(
            $expected,
            (new ImportSchedule())->quotesDue(new DateTimeImmutable($utc))->format('Y-m-d')
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function quotesProvider(): array
    {
        return [
            'the evening of the draw' => ['2026-12-23T20:00:00+00:00', '2026-12-19'],
            'Thursday, a minute early' => ['2026-12-24T10:59:59+00:00', '2026-12-19'],
            'Thursday at noon' => ['2026-12-24T11:00:00+00:00', '2026-12-23'],
            'Sunday at noon, in winter again since that night' => ['2026-10-25T11:00:00+00:00', '2026-10-24'],
            'Sunday, a minute early' => ['2026-10-25T10:59:59+00:00', '2026-10-21'],
        ];
    }

    public function testTheTimesCanBeSet(): void
    {
        $schedule = new ImportSchedule('21:45', '09:15');

        self::assertSame(
            '2026-12-19',
            $schedule->numbersDue(new DateTimeImmutable('2026-12-23T20:44:00+00:00'))->format('Y-m-d')
        );
        self::assertSame(
            '2026-12-23',
            $schedule->numbersDue(new DateTimeImmutable('2026-12-23T20:45:00+00:00'))->format('Y-m-d')
        );
        self::assertSame(
            '2026-12-23',
            $schedule->quotesDue(new DateTimeImmutable('2026-12-24T08:15:00+00:00'))->format('Y-m-d')
        );
    }

    public function testATimeThatIsNoneIsRefusedAtOnce(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ImportSchedule('8:30 pm');
    }
}
