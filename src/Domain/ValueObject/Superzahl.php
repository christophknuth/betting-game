<?php

declare(strict_types=1);

namespace BettingGame\Domain\ValueObject;

use BettingGame\Domain\Exception\InvalidArgumentException;

/**
 * The Superzahl, 0 to 9.
 *
 * It comes from the ticket serial number, not from a bet row - every row on a
 * ticket shares it. That is why it lives on Ticket and Draw, never on BetRow.
 */
final class Superzahl
{
    public const MIN = 0;
    public const MAX = 9;

    public function __construct(private int $value)
    {
        if ($value < self::MIN || $value > self::MAX) {
            throw new InvalidArgumentException(
                sprintf('Superzahl %d is outside %d-%d', $value, self::MIN, self::MAX)
            );
        }
    }

    /**
     * The Superzahl a Losnummer carries: its last digit.
     *
     * Only for a reference that is a Losnummer - seven digits, with or without
     * the spaces it is printed with. The field takes any reference, and the
     * last digit of `LOT-2026-01` says nothing about a Superzahl.
     */
    public static function fromLosnummer(string $reference): ?self
    {
        $digits = preg_replace('/\s+/', '', $reference) ?? '';

        return preg_match('/^\d{7}$/', $digits) === 1 ? new self((int) substr($digits, -1)) : null;
    }

    public function value(): int
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return (string) $this->value;
    }
}
