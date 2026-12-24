<?php

declare(strict_types=1);

namespace BettingGame\Tests\Unit\Infrastructure\Lottery;

use BettingGame\Application\Import\LotteryResultsException;
use BettingGame\Infrastructure\Auth\HttpFetcher;
use BettingGame\Infrastructure\Lottery\LottoHessen;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * B-32: reading what Lotto Hessen publishes. The two answers are real ones,
 * fetched on 2026-12-24.
 */
final class LottoHessenTest extends TestCase
{
    private const NUMBERS = '{"Datum":"23.12.2026","Ziehung":"Mittwoch","Superzahl":5,"Zahl":[37,45,33,8,16,36]}';

    private const QUOTES = '{"Datum":"19.12.2026","Ziehung":"Samstag","Gewinnklasse1":"0.00",'
        . '"Gewinnklasse2":"559112.30","Gewinnklasse3":"15506.00","Gewinnklasse4":"4585.30",'
        . '"Gewinnklasse5":"198.20","Gewinnklasse6":"50.70","Gewinnklasse7":"20.70","Gewinnklasse8":"10.90",'
        . '"Gewinnklasse9":"6.00","Jackpot1":"3099994.70","Jackpot2":"0.00"}';

    /** @var list<string> */
    private array $asked = [];

    public function testTheNumbersOfTheLastDraw(): void
    {
        $draw = $this->answering(self::NUMBERS)->lastDraw();

        self::assertSame('2026-12-23', $draw->date->format('Y-m-d'));
        self::assertSame([8, 16, 33, 36, 37, 45], $draw->numbers->toArray());
        self::assertSame(5, $draw->superzahl->value());
        self::assertSame(['https://example.test/info/gewinnzahlen/lotto'], $this->asked);
    }

    public function testTheQuotesOfAllNineClasses(): void
    {
        $quotes = $this->answering(self::QUOTES)->lastQuotes();

        self::assertSame('2026-12-19', $quotes->date->format('Y-m-d'));
        self::assertSame(
            [1 => 0.0, 559112.3, 15506.0, 4585.3, 198.2, 50.7, 20.7, 10.9, 6.0],
            $quotes->amounts
        );
        self::assertSame(['https://example.test/info/quoten/lotto'], $this->asked);
    }

    #[DataProvider('brokenNumbersProvider')]
    public function testNumbersThatAreNoDrawAreRefused(?string $body): void
    {
        $this->expectException(LotteryResultsException::class);
        $this->answering($body)->lastDraw();
    }

    /** @return array<string, array{0: string|null}> */
    public static function brokenNumbersProvider(): array
    {
        return [
            'no answer' => [null],
            'not JSON' => ['<html>Wartungsarbeiten</html>'],
            'five numbers' => [str_replace(',36]', ']', self::NUMBERS)],
            'the same number twice' => [str_replace(',36]', ',37]', self::NUMBERS)],
            'a number that is none of 49' => [str_replace(',36]', ',50]', self::NUMBERS)],
            'no Superzahl' => [str_replace('"Superzahl":5,', '', self::NUMBERS)],
            'a Superzahl that is none' => [str_replace('"Superzahl":5', '"Superzahl":10', self::NUMBERS)],
            'no date' => [str_replace('"Datum":"23.12.2026",', '', self::NUMBERS)],
            'a day that does not exist' => [str_replace('23.12.2026', '31.02.2026', self::NUMBERS)],
            'the date the specification announces' => [str_replace('23.12.2026', '2026-12-23', self::NUMBERS)],
        ];
    }

    #[DataProvider('brokenQuotesProvider')]
    public function testQuotesThatAreIncompleteAreRefused(string $body): void
    {
        $this->expectException(LotteryResultsException::class);
        $this->answering($body)->lastQuotes();
    }

    /** @return array<string, array{0: string}> */
    public static function brokenQuotesProvider(): array
    {
        return [
            'a class is missing' => [str_replace('"Gewinnklasse9":"6.00",', '', self::QUOTES)],
            'written the German way' => [str_replace('"559112.30"', '"559.112,30"', self::QUOTES)],
            'negative' => [str_replace('"6.00"', '"-6.00"', self::QUOTES)],
            'empty' => [str_replace('"6.00"', '""', self::QUOTES)],
        ];
    }

    private function answering(?string $body): LottoHessen
    {
        $fetcher = new class ($body, $this->asked) implements HttpFetcher {
            /** @param list<string> $asked */
            public function __construct(private ?string $body, private array &$asked)
            {
            }

            public function get(string $url): ?string
            {
                $this->asked[] = $url;

                return $this->body;
            }
        };

        return new LottoHessen($fetcher, 'https://example.test/info/');
    }
}
