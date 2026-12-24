<?php

declare(strict_types=1);

namespace BettingGame\Presentation\Console;

use BettingGame\Application\Command\CommandContext;
use BettingGame\Application\Command\RecordDrawCommand;
use BettingGame\Application\Command\RecordDrawHandler;
use BettingGame\Application\Import\ImportSchedule;
use BettingGame\Application\Import\LotteryResults;
use BettingGame\Application\Import\LotteryResultsException;
use BettingGame\Domain\Model\Draw;
use BettingGame\Domain\Repository\CommandLogRepositoryInterface;
use BettingGame\Domain\Repository\DrawImportRepositoryInterface;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Presentation\Http\ErrorMapper;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * B-32: fetches the numbers of a draw, and its quotes the day after.
 *
 * The numbers are recorded like an administrator would (B-08), under a name of
 * their own in the history. The quotes are only stored: they are money, and
 * booking them is an administrator's confirmation (B-09).
 *
 * **Each of the two is asked for once per draw**, whatever comes of it. A draw
 * that could not be fetched is entered by hand, and the log says so. What
 * somebody has already entered is not asked about at all, so nothing here ever
 * overwrites it.
 */
final class DrawImportRun
{
    /** Not a username: Keycloak does not allow the colon in one. */
    public const ISSUER = 'system:draw-import';

    private const COMMAND_TYPE = 'ImportDraw';

    public function __construct(
        private ImportSchedule $schedule,
        private LotteryResults $results,
        private DrawImportRepositoryInterface $imports,
        private DrawRepositoryInterface $draws,
        private TippYearRepositoryInterface $tippYears,
        private RecordDrawHandler $recordDraw,
        private CommandLogRepositoryInterface $commandLog,
        private CommandContext $context,
        private ErrorMapper $errors,
        private LoggerInterface $logger
    ) {
    }

    /** @return list<string> what happened, a sentence each - empty when nothing was due */
    public function run(DateTimeImmutable $now): array
    {
        return array_values(array_filter([$this->numbers($now), $this->quotes($now)]));
    }

    private function numbers(DateTimeImmutable $now): ?string
    {
        $date = $this->schedule->numbersDue($now);
        $tippYear = $this->tippYears->findCovering($date);

        if (
            $tippYear === null
            || $this->imports->wasAsked(DrawImportRepositoryInterface::NUMBERS, $date)
            || $this->draws->findByDate($date) !== null
            || !$this->imports->claim(DrawImportRepositoryInterface::NUMBERS, $date)
        ) {
            return null;
        }

        return $this->attempt(DrawImportRepositoryInterface::NUMBERS, $date, function () use ($date, $tippYear): void {
            $draw = $this->results->lastDraw();
            $this->assertSameDay($date, $draw->date);

            $this->record(new RecordDrawCommand(
                $tippYear->id(),
                $date->format('Y-m-d'),
                $draw->numbers->toArray(),
                $draw->superzahl->value()
            ));
        });
    }

    private function quotes(DateTimeImmutable $now): ?string
    {
        $date = $this->schedule->quotesDue($now);

        // The draw itself may be missing: its quotes are kept all the same, and
        // are there once somebody has entered the numbers.
        if (
            $this->tippYears->findCovering($date) === null
            || $this->imports->wasAsked(DrawImportRepositoryInterface::QUOTES, $date)
            || $this->draws->findByDate($date)?->status() === Draw::EVALUATED
            || !$this->imports->claim(DrawImportRepositoryInterface::QUOTES, $date)
        ) {
            return null;
        }

        return $this->attempt(DrawImportRepositoryInterface::QUOTES, $date, function () use ($date): void {
            $quotes = $this->results->lastQuotes();
            $this->assertSameDay($date, $quotes->date);

            $this->imports->saveQuotes($date, $quotes->amounts);
        });
    }

    /** @param callable(): void $import */
    private function attempt(string $kind, DateTimeImmutable $date, callable $import): string
    {
        $day = $date->format('Y-m-d');

        try {
            $import();
        } catch (Throwable $e) {
            $this->imports->finish($kind, $date, $e->getMessage());
            $this->logger->error("Draw import failed, $kind of $day have to be entered by hand", [
                'kind' => $kind,
                'drawDate' => $day,
                'exception' => $e,
            ]);

            return "The $kind of $day could not be imported: {$e->getMessage()}";
        }

        $this->imports->finish($kind, $date, null);
        $this->logger->info("Imported the $kind of $day", ['kind' => $kind, 'drawDate' => $day]);

        return "Imported the $kind of $day";
    }

    /** The source only knows its last draw, and that may still be the one before. */
    private function assertSameDay(DateTimeImmutable $expected, DateTimeImmutable $published): void
    {
        if ($expected->format('Y-m-d') !== $published->format('Y-m-d')) {
            throw new LotteryResultsException(
                "Not published yet, the last ones are of {$published->format('Y-m-d')}"
            );
        }
    }

    private function record(RecordDrawCommand $command): void
    {
        $commandId = Uuid::uuid4()->toString();
        $this->commandLog->claim(
            $commandId,
            self::COMMAND_TYPE,
            null,
            self::ISSUER,
            hash('sha256', self::COMMAND_TYPE . "\n" . $command->drawDate)
        );
        $this->context->begin($commandId, self::ISSUER);

        try {
            $result = $this->recordDraw->handle($command);
        } catch (Throwable $e) {
            $this->commandLog->markFailed($commandId, $this->errors->toResponse($e)->statusCode(), $e->getMessage());

            throw $e;
        } finally {
            $this->context->end();
        }

        $this->commandLog->markCompleted(
            $commandId,
            202,
            json_encode(['commandId' => $commandId] + $result->toArray(), JSON_THROW_ON_ERROR),
            $result->resourceId
        );
    }
}
