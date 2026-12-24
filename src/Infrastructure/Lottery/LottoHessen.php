<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\Lottery;

use BettingGame\Application\Import\LotteryResults;
use BettingGame\Application\Import\LotteryResultsException;
use BettingGame\Application\Import\PublishedDraw;
use BettingGame\Application\Import\PublishedQuotes;
use BettingGame\Domain\Exception\DomainException;
use BettingGame\Domain\ValueObject\LottoNumbers;
use BettingGame\Domain\ValueObject\Superzahl;
use BettingGame\Domain\ValueObject\WinningClass;
use BettingGame\Infrastructure\Auth\HttpFetcher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The "Spielinformationen" of Lotto Hessen.
 *
 * https://services.lotto-hessen.de/spielinformationen/q/openapi names the
 * endpoints but not the fields that matter here, and it announces dates in a
 * format the answers do not use. What is read below is what the answers looked
 * like on 2026-12-24. Nothing guards it against changing, so nothing is
 * guessed either: whatever does not look exactly like that is refused, and an
 * administrator enters the draw by hand as before.
 */
final class LottoHessen implements LotteryResults
{
    public function __construct(
        private HttpFetcher $http,
        private string $baseUrl
    ) {
    }

    public function lastDraw(): PublishedDraw
    {
        $data = $this->get('gewinnzahlen/lotto');
        $numbers = $data['Zahl'] ?? null;
        $superzahl = $data['Superzahl'] ?? null;

        if (!is_array($numbers) || !is_int($superzahl)) {
            throw new LotteryResultsException('The answer has no numbers or no Superzahl');
        }

        try {
            return new PublishedDraw(
                $this->date($data),
                LottoNumbers::fromMixed($numbers),
                new Superzahl($superzahl)
            );
        } catch (DomainException $e) {
            throw new LotteryResultsException('The numbers are not a draw: ' . $e->getMessage(), 0, $e);
        }
    }

    public function lastQuotes(): PublishedQuotes
    {
        $data = $this->get('quoten/lotto');
        $amounts = [];

        for ($class = WinningClass::MIN; $class <= WinningClass::MAX; $class++) {
            $amount = $data["Gewinnklasse$class"] ?? null;

            // All nine or none: a missing class would look like one nobody won
            if (!is_string($amount) || preg_match('/^\d+\.\d{2}$/', $amount) !== 1) {
                throw new LotteryResultsException("The answer has no amount for winning class $class");
            }

            $amounts[$class] = (float) $amount;
        }

        return new PublishedQuotes($this->date($data), $amounts);
    }

    /** @return array<mixed> */
    private function get(string $path): array
    {
        $body = $this->http->get(rtrim($this->baseUrl, '/') . '/' . $path);

        if ($body === null) {
            throw new LotteryResultsException("No answer for $path");
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new LotteryResultsException("The answer for $path is not JSON");
        }

        return $data;
    }

    /** @param array<mixed> $data */
    private function date(array $data): DateTimeImmutable
    {
        $value = $data['Datum'] ?? null;
        $date = is_string($value)
            ? DateTimeImmutable::createFromFormat('!d.m.Y', $value, new DateTimeZone('UTC'))
            : false;

        // Compared with what was read, because 31.02. is quietly the 3rd of March
        if ($date === false || $date->format('d.m.Y') !== $value) {
            throw new LotteryResultsException('The answer has no date');
        }

        return $date;
    }
}
