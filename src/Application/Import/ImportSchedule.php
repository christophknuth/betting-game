<?php

declare(strict_types=1);

namespace BettingGame\Application\Import;

use BettingGame\Domain\ValueObject\DrawSchedule;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

/**
 * B-32: which draw it is time to ask about.
 *
 * The numbers on the evening of the draw, the quotes at noon the day after.
 * Both are times on a clock in Germany, and the containers run on UTC - taken
 * literally there, "20:30" would be half past nine or half past ten.
 *
 * It answers with the *latest* draw whose moment has passed, however long ago
 * that was. A run that was down at half past eight therefore still asks when it
 * comes back; that it asks only once is not decided here but by
 * DrawImportRepositoryInterface::claim().
 */
final class ImportSchedule
{
    public const ZONE = 'Europe/Berlin';

    /** Wednesday to Saturday to Wednesday, and one more day for the quotes. */
    private const DAYS_BACK = 8;

    public function __construct(
        private string $numbersAt = '20:30',
        private string $quotesAt = '12:00'
    ) {
        // Refused at once rather than on the evening it matters
        foreach ([$numbersAt, $quotesAt] as $time) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                throw new InvalidArgumentException("$time is not a time of day, expected HH:MM");
            }
        }
    }

    /** The day of the draw whose numbers are due. */
    public function numbersDue(DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->latestDraw($now, 0, $this->numbersAt);
    }

    /** The day of the draw whose quotes are due. */
    public function quotesDue(DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->latestDraw($now, 1, $this->quotesAt);
    }

    /**
     * The first moment after this one at which either of them becomes due.
     *
     * Begins the day before: the quotes of a draw follow a day after it.
     */
    public function next(DateTimeImmutable $after): DateTimeImmutable
    {
        $today = $after->setTimezone(new DateTimeZone(self::ZONE))->modify('midnight');

        for ($ahead = -1; $ahead <= self::DAYS_BACK; $ahead++) {
            $day = $today->modify("$ahead days");

            if (!DrawSchedule::isDrawDay($day)) {
                continue;
            }

            foreach ([$day->modify($this->numbersAt), $day->modify("+1 day {$this->quotesAt}")] as $moment) {
                if ($moment > $after) {
                    return $moment;
                }
            }
        }

        throw new LogicException('Two draws a week, and none of them in the next eight days');
    }

    private function latestDraw(DateTimeImmutable $now, int $daysAfter, string $time): DateTimeImmutable
    {
        $today = $now->setTimezone(new DateTimeZone(self::ZONE))->modify('midnight');

        for ($back = 0; $back <= self::DAYS_BACK; $back++) {
            $day = $today->modify("-$back days");

            if (DrawSchedule::isDrawDay($day) && $day->modify("+$daysAfter days $time") <= $now) {
                return $day;
            }
        }

        throw new LogicException('Two draws a week, and none of them in the last eight days');
    }
}
