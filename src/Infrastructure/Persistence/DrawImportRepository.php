<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\Persistence;

use BettingGame\Domain\Repository\DrawImportRepositoryInterface;
use BettingGame\Domain\ValueObject\DateRange;
use BettingGame\Support\Row;
use DateTimeImmutable;
use PDOException;

final class DrawImportRepository implements DrawImportRepositoryInterface
{
    public function __construct(private Db $db)
    {
    }

    public function wasAsked(string $kind, DateTimeImmutable $drawDate): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM draw_import WHERE kind = ? AND draw_date = ?',
            [$kind, $drawDate->format('Y-m-d')]
        ) !== null;
    }

    public function claim(string $kind, DateTimeImmutable $drawDate): bool
    {
        try {
            $this->db->execute(
                "INSERT INTO draw_import (kind, draw_date, outcome, asked_at) VALUES (?, ?, 'asked', NOW(6))",
                [$kind, $drawDate->format('Y-m-d')]
            );

            return true;
        } catch (PDOException $e) {
            // The primary key decides between two runs, not wasAsked()
            if ($e->getCode() === '23000') {
                return false;
            }

            throw $e;
        }
    }

    public function finish(string $kind, DateTimeImmutable $drawDate, ?string $failure): void
    {
        $this->db->execute(
            'UPDATE draw_import SET outcome = ?, failure = ? WHERE kind = ? AND draw_date = ?',
            [$failure === null ? 'imported' : 'failed', $failure, $kind, $drawDate->format('Y-m-d')]
        );
    }

    public function saveQuotes(DateTimeImmutable $drawDate, array $amounts): void
    {
        $this->db->execute(
            'INSERT INTO draw_quote (draw_date, amounts, fetched_at) VALUES (?, ?, NOW(6))
             ON DUPLICATE KEY UPDATE amounts = VALUES(amounts), fetched_at = VALUES(fetched_at)',
            [$drawDate->format('Y-m-d'), json_encode($amounts, JSON_THROW_ON_ERROR)]
        );
    }

    public function quotesWithin(DateRange $range): array
    {
        $quotes = [];

        foreach (
            $this->db->fetchAll(
                'SELECT draw_date, amounts, fetched_at FROM draw_quote
                 WHERE draw_date BETWEEN ? AND ? ORDER BY draw_date',
                [$range->start()->format('Y-m-d'), $range->end()->format('Y-m-d')]
            ) as $row
        ) {
            $stored = Row::json($row, 'amounts');
            $amounts = [];

            foreach (array_keys($stored) as $class) {
                $amounts[(int) $class] = Row::float($stored, (string) $class);
            }

            $quotes[] = [
                'drawDate' => Row::string($row, 'draw_date'),
                'fetchedAt' => new DateTimeImmutable(Row::string($row, 'fetched_at')),
                'amounts' => $amounts,
            ];
        }

        return $quotes;
    }
}
