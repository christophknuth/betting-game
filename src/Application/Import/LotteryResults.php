<?php

declare(strict_types=1);

namespace BettingGame\Application\Import;

/**
 * B-32: where the results of 6 aus 49 are published.
 *
 * Both methods know the *last* draw only, and the two may be different ones:
 * the quotes follow the numbers by hours. Whoever asks compares the date.
 */
interface LotteryResults
{
    /** @throws LotteryResultsException */
    public function lastDraw(): PublishedDraw;

    /** @throws LotteryResultsException */
    public function lastQuotes(): PublishedQuotes;
}
