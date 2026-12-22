<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

use BettingGame\Domain\Model\Fee;
use BettingGame\Support\Row;

/**
 * What a fee still asks for, or gives back.
 *
 * Until tickets could be corrected (B-31) the status said it all: open was the
 * whole amount and paid was nothing. Now a payment can fall short of the amount
 * or go beyond it, and both views of the fees have to say so in the same way.
 */
final class FeeBalance
{
    /**
     * @param array<string, mixed> $row a row of `fee`
     *
     * @return array{paidAmount: float, openAmount: float, creditAmount: float}
     */
    public static function of(array $row): array
    {
        $paid = Row::float($row, 'paid_amount');
        $difference = round(Row::float($row, 'amount') - $paid, 2);

        return [
            'paidAmount' => $paid,
            'openAmount' => Row::string($row, 'payment_status') === Fee::OPEN ? $difference : 0.0,
            'creditAmount' => max(0.0, -$difference),
        ];
    }
}
