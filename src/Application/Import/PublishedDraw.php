<?php

declare(strict_types=1);

namespace BettingGame\Application\Import;

use BettingGame\Domain\ValueObject\LottoNumbers;
use BettingGame\Domain\ValueObject\Superzahl;
use DateTimeImmutable;

/** B-32: a draw as the lottery company published it. */
final class PublishedDraw
{
    public function __construct(
        public readonly DateTimeImmutable $date,
        public readonly LottoNumbers $numbers,
        public readonly Superzahl $superzahl
    ) {
    }
}
