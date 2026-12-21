<?php

declare(strict_types=1);

namespace BettingGame\Presentation\Http;

/**
 * What a draw won, as a request states it: a total or the amounts per class.
 *
 * Read in two places - recording the winnings (B-09, B-23) and correcting a
 * distribution (B-29) - which take the same shape because they mean the same
 * thing. Which of the two forms may be there is a domain rule and is answered
 * by WinningStatement, not here.
 */
final class WinningsInput
{
    /**
     * What one row of each winning class was paid - the second way of stating
     * what the ticket won (B-23).
     *
     * Omitting it is normal, and then the ticket total has to be there instead.
     * What is not acceptable is a half-filled entry, so anything present has to
     * carry both a class and an amount.
     *
     * @param array<string, mixed> $body
     *
     * @return list<array{winningClass: int, amountPerRow: float}>
     */
    public static function classes(array $body): array
    {
        $raw = $body['winningClasses'] ?? null;

        if ($raw === null) {
            return [];
        }

        if (!is_array($raw)) {
            throw new InvalidInputException('winningClasses must be an array');
        }

        $classes = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new InvalidInputException('Each winning class must be an object');
            }

            /** @var array<string, mixed> $entry */
            $classes[] = [
                'winningClass' => Input::int($entry, 'winningClass'),
                'amountPerRow' => Input::float($entry, 'amountPerRow'),
            ];
        }

        return $classes;
    }
}
