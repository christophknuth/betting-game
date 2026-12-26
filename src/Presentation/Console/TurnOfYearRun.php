<?php

declare(strict_types=1);

namespace BettingGame\Presentation\Console;

use BettingGame\Application\Clock\Timetable;
use BettingGame\Application\Command\CommandContext;
use BettingGame\Application\Command\TurnOfYearHandler;
use BettingGame\Domain\Repository\CommandLogRepositoryInterface;
use BettingGame\Presentation\Http\ErrorMapper;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * B-20 as it is run: what the Kernel is for a request, this is for the clock.
 *
 * The change goes into the command log and into the events' history like any
 * other write, under a name of its own. Who reads later why a year ended must
 * not take it for something an administrator did.
 */
final class TurnOfYearRun
{
    /** Not a username: Keycloak does not allow the colon in one. */
    public const ISSUER = 'system:turn-of-year';

    private const COMMAND_TYPE = 'TurnOfYear';

    public function __construct(
        private TurnOfYearHandler $handler,
        private CommandLogRepositoryInterface $commandLog,
        private CommandContext $context,
        private ErrorMapper $errors,
        private LoggerInterface $logger
    ) {
    }

    /** Returns what happened, in a sentence for whoever ran it. */
    public function run(DateTimeImmutable $now): string
    {
        $today = Timetable::today($now);
        $turn = $this->handler->due($today);

        if ($turn->waiting !== null) {
            $this->logger->warning(sprintf(
                'Tipp year %s cannot start, it has no bet periods',
                $turn->waiting->name()
            ), ['tippYearId' => $turn->waiting->id()]);
        }

        if (!$turn->isDue()) {
            return 'Nothing to do';
        }

        $commandId = Uuid::uuid4()->toString();
        $this->commandLog->claim(
            $commandId,
            self::COMMAND_TYPE,
            null,
            self::ISSUER,
            hash('sha256', self::COMMAND_TYPE . "\n" . $today->format('Y-m-d'))
        );
        $this->context->begin($commandId, self::ISSUER);

        try {
            $result = $this->handler->handle($turn);
        } catch (Throwable $e) {
            $this->commandLog->markFailed($commandId, $this->errors->toResponse($e)->statusCode(), $e->getMessage());

            // Two runs at the same moment both saw something to do, and one of
            // them is refused. Whether that is what happened is asked of the
            // years and not of the exception: if nothing is due any more, the
            // other one did it.
            if (!$this->handler->due($today)->isDue()) {
                return 'Nothing to do, another run was quicker';
            }

            throw $e;
        } finally {
            $this->context->end();
        }

        $body = ['commandId' => $commandId] + $result->toArray();
        $this->commandLog->markCompleted(
            $commandId,
            202,
            json_encode($body, JSON_THROW_ON_ERROR),
            $result->resourceId
        );
        $this->logger->info('Command accepted', [
            'command' => self::COMMAND_TYPE,
            'commandId' => $commandId,
            'actor' => self::ISSUER,
            'resourceId' => $result->resourceId,
            'message' => $result->message,
        ]);

        return $result->message ?? '';
    }
}
