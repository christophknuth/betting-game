<?php

declare(strict_types=1);

namespace BettingGame\Presentation\Controller;

use BettingGame\Application\Query\GetDrawsHandler;
use BettingGame\Application\Query\GetDrawsQuery;
use BettingGame\Application\Query\GetTicketsHandler;
use BettingGame\Application\Query\GetTicketsQuery;
use BettingGame\Domain\Exception\UnauthorizedAccessException;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Presentation\Http\Authorization;
use BettingGame\Presentation\Http\Input;
use BettingGame\Presentation\Http\JsonResponse;
use BettingGame\Presentation\Http\Request;

/**
 * B-05 and B-30: the draws of a tipp year with what the ticket won, and the
 * tickets themselves.
 *
 * Open to every member of the year rather than to one participant: this is the
 * syndicate's shared result, the same figures for all of them. But only to
 * them. Since B-24 the answer carries every row with the name of whoever plays
 * it, and the realm lets anybody create an account - so being signed in says
 * nothing about belonging to the syndicate.
 */
final class TippYearController
{
    public function __construct(
        private GetDrawsHandler $draws,
        private GetTicketsHandler $tickets,
        private TippYearRepositoryInterface $tippYears
    ) {
    }

    /** @param array<string, string> $params */
    public function draws(Request $request, array $params): JsonResponse
    {
        $tippYearId = Input::pathInt($params, 'tippYearId');
        $this->requireMembership($request, $tippYearId);

        return JsonResponse::ok(
            $this->draws->handle(
                new GetDrawsQuery(
                    $tippYearId,
                    $request->queryParam('status'),
                    $request->queryBool('withWinningsOnly')
                )
            )->toArray()
        );
    }

    /**
     * B-30: what is printed on the tickets of the year, and whose row is which.
     *
     * @param array<string, string> $params
     */
    public function tickets(Request $request, array $params): JsonResponse
    {
        $tippYearId = Input::pathInt($params, 'tippYearId');
        $this->requireMembership($request, $tippYearId);

        return JsonResponse::ok($this->tickets->handle(new GetTicketsQuery($tippYearId))->toArray());
    }

    /**
     * Before the query, like `requireSelf()`: answering 404 for a year that
     * does not exist and 403 for one that does would tell an outsider which.
     *
     * The administrator passes without being a member - unlike the participant
     * routes, this is also the endpoint their own draws view reads.
     *
     * @throws UnauthorizedAccessException
     */
    private function requireMembership(Request $request, int $tippYearId): void
    {
        if (Authorization::isAdmin($request)) {
            return;
        }

        if (!$this->tippYears->hasPlayed($tippYearId, Authorization::participantId($request))) {
            throw new UnauthorizedAccessException('Only members of this tipp year may see its draws and tickets');
        }
    }
}
