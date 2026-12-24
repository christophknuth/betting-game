<?php

declare(strict_types=1);

namespace BettingGame\Application\Import;

use RuntimeException;

/** The results could not be fetched, or are not what they are supposed to be. */
final class LotteryResultsException extends RuntimeException
{
}
