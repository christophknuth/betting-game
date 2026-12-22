<?php

declare(strict_types=1);

namespace BettingGame\Presentation\Controller;

use BettingGame\Application\Command\CorrectTicketCommand;
use BettingGame\Application\Command\CorrectTicketHandler;
use BettingGame\Presentation\Http\Input;
use BettingGame\Presentation\Http\InvalidInputException;
use BettingGame\Presentation\Http\JsonResponse;
use BettingGame\Presentation\Http\Request;

/** B-31: a ticket that has been handed in, and was entered wrongly. */
final class AdminTicketController
{
    public function __construct(
        private CorrectTicketHandler $correctTicket
    ) {
    }

    /** @param array<string, string> $params */
    public function correct(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->correctTicket->handle(new CorrectTicketCommand(
                Input::pathInt($params, 'ticketId'),
                Input::date($body, 'periodStart'),
                // Optional for the tickets that never had them. Of any other
                // the ticket itself demands both.
                Input::optionalInt($body, 'durationWeeks'),
                Input::optionalString($body, 'drawDays'),
                Input::optionalInt($body, 'superzahl'),
                Input::optionalString($body, 'lotteryReference'),
                $this->rows($body)
            ))->toArray()
        );
    }

    /**
     * Only the rows that are wrong on the ticket; the others keep their numbers.
     *
     * @param array<string, mixed> $body
     *
     * @return array<int, list<int>> bet row id => the six numbers
     */
    private function rows(array $body): array
    {
        $raw = $body['rows'] ?? [];

        if (!is_array($raw)) {
            throw new InvalidInputException('rows must be an array');
        }

        $rows = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new InvalidInputException('Each row must be an object');
            }

            /** @var array<string, mixed> $entry */
            $rows[Input::int($entry, 'betRowId')] = Input::intList($entry, 'numbers');
        }

        return $rows;
    }
}
