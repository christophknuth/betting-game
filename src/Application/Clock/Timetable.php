<?php

declare(strict_types=1);

namespace BettingGame\Application\Clock;

use BettingGame\Application\Import\ImportSchedule;
use DateTimeImmutable;
use DateTimeZone;

/**
 * When something may be due next, so that nobody has to ask in between.
 *
 * Two things happen in the syndicate without anybody there to do them: a tipp
 * year ends (B-20), and a draw is published (B-32). Both at moments known
 * beforehand, which is why the `clock` container sleeps until the next one
 * instead of looking every minute.
 *
 * It only says when to look. What is due then is decided by whoever does the
 * work, and a look too many finds nothing.
 */
final class Timetable
{
    /** Past midnight by more than two clocks are likely to differ. */
    private const NIGHTLY_AT = '00:05';

    /** @param ImportSchedule|null $imports null while the import is switched off */
    public function __construct(private ?ImportSchedule $imports)
    {
    }

    /** The first appointment after this moment, which itself does not count. */
    public function next(DateTimeImmutable $after): DateTimeImmutable
    {
        $local = $after->setTimezone(new DateTimeZone(ImportSchedule::ZONE));
        $nightly = $local->modify('today ' . self::NIGHTLY_AT);

        if ($nightly <= $after) {
            $nightly = $local->modify('tomorrow ' . self::NIGHTLY_AT);
        }

        return $this->imports === null ? $nightly : min($nightly, $this->imports->next($after));
    }

    /**
     * How long to sleep after a run.
     *
     * Two moments, because a run takes time: an appointment that passes while
     * it is under way was not looked at, and counting from its end would skip
     * it. Rounded up, since a second early finds nothing due.
     */
    public function secondsUntilNext(DateTimeImmutable $began, DateTimeImmutable $now): int
    {
        $seconds = (float) $this->next($began)->format('U.u') - (float) $now->format('U.u');

        return max(0, (int) ceil($seconds));
    }

    /**
     * The date in Germany, as the date it is compared with.
     *
     * The containers run on UTC, where it is still yesterday at five past
     * midnight - the run that is there to end a year would find it running.
     */
    public static function today(DateTimeImmutable $now): DateTimeImmutable
    {
        return new DateTimeImmutable(
            $now->setTimezone(new DateTimeZone(ImportSchedule::ZONE))->format('Y-m-d')
        );
    }
}
