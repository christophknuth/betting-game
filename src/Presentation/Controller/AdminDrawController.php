<?php

declare(strict_types=1);

namespace BettingGame\Presentation\Controller;

use BettingGame\Application\Command\CorrectDrawCommand;
use BettingGame\Application\Command\CorrectDrawHandler;
use BettingGame\Application\Command\RecordDrawCommand;
use BettingGame\Application\Command\RecordDrawHandler;
use BettingGame\Application\Command\RecordDrawWinningsCommand;
use BettingGame\Application\Command\RecordDrawWinningsHandler;
use BettingGame\Application\Query\GetDrawQuotesHandler;
use BettingGame\Application\Query\GetDrawQuotesQuery;
use BettingGame\Presentation\Http\Input;
use BettingGame\Presentation\Http\JsonResponse;
use BettingGame\Presentation\Http\Request;
use BettingGame\Presentation\Http\WinningsInput;

/**
 * B-08 and B-09: the draw, and what the ticket won in it. B-32: the imported
 * quotes that wait for the second of them.
 */
final class AdminDrawController
{
    public function __construct(
        private RecordDrawHandler $recordDraw,
        private CorrectDrawHandler $correctDraw,
        private RecordDrawWinningsHandler $recordWinnings,
        private GetDrawQuotesHandler $quotes
    ) {
    }

    /**
     * B-32
     *
     * @param array<string, string> $params
     */
    public function quotes(Request $request, array $params): JsonResponse
    {
        return JsonResponse::ok(
            $this->quotes->handle(new GetDrawQuotesQuery(Input::pathInt($params, 'tippYearId')))->toArray()
        );
    }

    /**
     * B-08
     *
     * @param array<string, string> $params
     */
    public function record(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->recordDraw->handle(new RecordDrawCommand(
                Input::int($body, 'tippYearId'),
                Input::date($body, 'drawDate'),
                Input::intList($body, 'numbers'),
                Input::int($body, 'superzahl')
            ))->toArray()
        );
    }

    /**
     * B-28: the draw as it should have been entered.
     *
     * The same three fields as recording it, all of them required - a
     * correction states what is right rather than what changed. Which of them
     * may still be changed at all is the aggregate's business.
     *
     * @param array<string, string> $params
     */
    public function correct(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->correctDraw->handle(new CorrectDrawCommand(
                Input::pathInt($params, 'drawId'),
                Input::date($body, 'drawDate'),
                Input::intList($body, 'numbers'),
                Input::int($body, 'superzahl')
            ))->toArray()
        );
    }

    /**
     * B-09, B-23
     *
     * @param array<string, string> $params
     */
    public function recordWinnings(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->recordWinnings->handle(new RecordDrawWinningsCommand(
                Input::pathInt($params, 'drawId'),
                // Optional as of B-23, but only in the sense that the amounts
                // per class replace it. Which of the two belongs there is a
                // domain rule and is answered by WinningStatement, not here.
                Input::optionalFloat($body, 'totalAmount'),
                WinningsInput::classes($body)
            ))->toArray()
        );
    }
}
