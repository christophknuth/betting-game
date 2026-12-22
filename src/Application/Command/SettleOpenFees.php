<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Repository\FeeRepositoryInterface;
use DateTimeImmutable;

/**
 * A distribution ends every open payment of its year (B-13).
 *
 * What somebody still owed has been taken off their share, so it is as good as
 * paid. Asking for it afterwards would mean paying an amount to have it handed
 * straight back. That holds for the part a share was too small to cover as
 * well: the year is settled, and nobody is sent a bill for it.
 *
 * Used by the distribution and by its correction (B-29), which finds an open
 * fee where a ticket was entered in between, or where the distribution is from
 * before fees were settled at all. Always inside the transaction that books the
 * shares: a fee settled without a share it came off would be money gone.
 */
final class SettleOpenFees
{
    public function __construct(
        private FeeRepositoryInterface $fees
    ) {
    }

    public function of(int $tippYearId, ?string $bookedBy): void
    {
        $now = new DateTimeImmutable();

        foreach ($this->fees->findOpenOf($tippYearId) as $fee) {
            $fee->settleWithDistribution($now, $bookedBy);
            $this->fees->save($fee);
        }
    }
}
