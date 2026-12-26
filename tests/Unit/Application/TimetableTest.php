<?php

declare(strict_types=1);

namespace BettingGame\Tests\Unit\Application;

use BettingGame\Application\Clock\Timetable;
use BettingGame\Application\Import\ImportSchedule;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * B-20 and B-32: when the `clock` container has to be awake again.
 *
 * Asked in UTC as the containers do, answered on a German clock. 23 December
 * 2026 is a Wednesday, and there is a draw on it.
 */
final class TimetableTest extends TestCase
{
    #[DataProvider('nightProvider')]
    public function testWithoutTheImportItIsOnceANight(string $utc, string $expected): void
    {
        self::assertSame($expected, $this->next(new Timetable(null), $utc));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function nightProvider(): array
    {
        return [
            'during the day' => ['2026-12-23T12:00:00+00:00', '2026-12-24 00:05'],
            'past midnight in Germany, not yet in UTC' => ['2026-12-23T23:01:00+00:00', '2026-12-24 00:05'],
            'on the dot it is the next one' => ['2026-12-23T23:05:00+00:00', '2026-12-25 00:05'],
            'summer' => ['2026-07-22T22:04:59+00:00', '2026-07-23 00:05'],
            'the night the clocks go forward' => ['2026-03-28T23:05:00+00:00', '2026-03-30 00:05'],
            'the night the clocks go back' => ['2026-10-24T22:05:00+00:00', '2026-10-26 00:05'],
        ];
    }

    /** A whole week, each appointment asked for from the one before. */
    public function testWithTheImportItIsElevenTimesAWeek(): void
    {
        $timetable = new Timetable(new ImportSchedule());
        $now = new DateTimeImmutable('2026-12-21T12:00:00+00:00');
        $week = [];

        for ($i = 0; $i < 11; $i++) {
            $now = $timetable->next($now);
            $week[] = $now->format('D H:i');
        }

        self::assertSame([
            'Tue 00:05',
            'Wed 00:05', 'Wed 20:30',
            'Thu 00:05', 'Thu 12:00',
            'Fri 00:05',
            'Sat 00:05', 'Sat 20:30',
            'Sun 00:05', 'Sun 12:00',
            'Mon 00:05',
        ], $week);
    }

    public function testTheTimesOfTheImportCanBeSet(): void
    {
        $timetable = new Timetable(new ImportSchedule('21:45', '09:15'));

        self::assertSame('2026-12-23 21:45', $this->next($timetable, '2026-12-23T12:00:00+00:00'));
        self::assertSame('2026-12-24 09:15', $this->next($timetable, '2026-12-24T00:00:00+00:00'));
    }

    /** Whatever is due at the moment it wakes up is due by the import's own rule. */
    public function testAtEachAppointmentOfTheImportSomethingBecomesDue(): void
    {
        $schedule = new ImportSchedule();
        $numbers = $schedule->next(new DateTimeImmutable('2026-12-23T12:00:00+00:00'));
        $quotes = $schedule->next($numbers);

        self::assertSame('2026-12-19', $schedule->numbersDue($numbers->modify('-1 second'))->format('Y-m-d'));
        self::assertSame('2026-12-23', $schedule->numbersDue($numbers)->format('Y-m-d'));
        self::assertSame('2026-12-19', $schedule->quotesDue($quotes->modify('-1 second'))->format('Y-m-d'));
        self::assertSame('2026-12-23', $schedule->quotesDue($quotes)->format('Y-m-d'));
    }

    #[DataProvider('secondsProvider')]
    public function testTheSecondsCountFromNowAndNotFromTheRun(string $began, string $now, int $expected): void
    {
        self::assertSame($expected, (new Timetable(new ImportSchedule()))->secondsUntilNext(
            new DateTimeImmutable($began),
            new DateTimeImmutable($now)
        ));
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> */
    public static function secondsProvider(): array
    {
        return [
            'a run of ten seconds' => ['2026-12-23T19:00:00+00:00', '2026-12-23T19:00:10+00:00', 1790],
            // Looked at nothing yet, and half past eight went by meanwhile
            'an appointment during the run' => ['2026-12-23T19:29:55+00:00', '2026-12-23T19:30:02+00:00', 0],
            // Rounded up, or it would wake a moment early
            'fractions' => ['2026-12-23T19:29:50.700+00:00', '2026-12-23T19:29:50.700+00:00', 10],
        ];
    }

    #[DataProvider('todayProvider')]
    public function testTheDayBeginsWhenItDoesInGermany(string $utc, string $expected): void
    {
        self::assertSame($expected, Timetable::today(new DateTimeImmutable($utc))->format('Y-m-d H:i'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function todayProvider(): array
    {
        return [
            'five past midnight in winter' => ['2025-11-30T23:05:00+00:00', '2025-12-01 00:00'],
            'five past midnight in summer' => ['2026-06-30T22:05:00+00:00', '2026-07-01 00:00'],
            'a minute before' => ['2025-11-30T22:59:00+00:00', '2025-11-30 00:00'],
        ];
    }

    private function next(Timetable $timetable, string $utc): string
    {
        $next = $timetable->next(new DateTimeImmutable($utc));

        return $next->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i');
    }
}
