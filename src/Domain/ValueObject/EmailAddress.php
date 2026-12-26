<?php

declare(strict_types=1);

namespace BettingGame\Domain\ValueObject;

use BettingGame\Domain\Exception\InvalidArgumentException;

/** B-33: where a participant can be written to. */
final class EmailAddress
{
    /** What can be delivered to, and what the column holds. The filter below lets longer ones pass. */
    private const MAX_LENGTH = 254;

    private string $value;

    public function __construct(string $value)
    {
        $trimmed = trim($value);

        // The message does not repeat what was typed: it is kept in the command
        // log, and an address must not end up there.
        if (strlen($trimmed) > self::MAX_LENGTH || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid email address');
        }

        $this->value = $trimmed;
    }

    /**
     * For an address the caller did not type and cannot correct.
     *
     * One from the realm that is no use to us means no address, not a request
     * that fails over something its sender never entered.
     */
    public static function tryFrom(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        try {
            return new self($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function value(): string
    {
        return $this->value;
    }
}
