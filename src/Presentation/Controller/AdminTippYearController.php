<?php

declare(strict_types=1);

namespace BettingGame\Presentation\Controller;

use BettingGame\Application\Command\AddMemberCommand;
use BettingGame\Application\Command\AddMemberHandler;
use BettingGame\Application\Command\AssignSuccessorCommand;
use BettingGame\Application\Command\AssignSuccessorHandler;
use BettingGame\Application\Command\ChangeTippYearStatusCommand;
use BettingGame\Application\Command\ChangeTippYearStatusHandler;
use BettingGame\Application\Command\CorrectPayoutCommand;
use BettingGame\Application\Command\CorrectPayoutHandler;
use BettingGame\Application\Command\CreateBetPeriodCommand;
use BettingGame\Application\Command\CreateBetPeriodHandler;
use BettingGame\Application\Command\CreateTippYearCommand;
use BettingGame\Application\Command\CreateTippYearHandler;
use BettingGame\Application\Command\DistributePayoutCommand;
use BettingGame\Application\Command\DistributePayoutHandler;
use BettingGame\Application\Command\RecordDrawWinningsCommand;
use BettingGame\Application\Command\SubmitTicketCommand;
use BettingGame\Application\Command\SubmitTicketHandler;
use BettingGame\Application\Command\UnbookedPayment;
use BettingGame\Application\Query\GetBetPeriodsHandler;
use BettingGame\Application\Query\GetBetPeriodsQuery;
use BettingGame\Application\Query\GetPayoutHandler;
use BettingGame\Application\Query\GetPayoutQuery;
use BettingGame\Application\Query\GetTippYearsHandler;
use BettingGame\Application\Query\GetTippYearsQuery;
use BettingGame\Presentation\Http\Authorization;
use BettingGame\Presentation\Http\Input;
use BettingGame\Presentation\Http\InvalidInputException;
use BettingGame\Presentation\Http\JsonResponse;
use BettingGame\Presentation\Http\Request;
use BettingGame\Presentation\Http\WinningsInput;

/**
 * The tipp year and everything the administrator sets up around it:
 * B-10, B-14, B-11, B-12, B-13, B-18, B-19 and B-29.
 */
final class AdminTippYearController
{
    public function __construct(
        private CreateTippYearHandler $createTippYear,
        private CreateBetPeriodHandler $createBetPeriod,
        private AddMemberHandler $addMember,
        private SubmitTicketHandler $submitTicket,
        private DistributePayoutHandler $distributePayout,
        private CorrectPayoutHandler $correctPayout,
        private ChangeTippYearStatusHandler $changeTippYearStatus,
        private AssignSuccessorHandler $assignSuccessor,
        private GetTippYearsHandler $tippYears,
        private GetBetPeriodsHandler $betPeriods,
        private GetPayoutHandler $payout
    ) {
    }

    /**
     * B-18
     *
     * @param array<string, string> $params
     */
    public function changeStatus(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->changeTippYearStatus->handle(new ChangeTippYearStatusCommand(
                Input::pathInt($params, 'tippYearId'),
                Input::string($body, 'status')
            ))->toArray()
        );
    }

    /**
     * B-19
     *
     * @param array<string, string> $params
     */
    public function assignSuccessor(Request $request, array $params): JsonResponse
    {
        return JsonResponse::accepted(
            $this->assignSuccessor->handle(new AssignSuccessorCommand(
                Input::pathInt($params, 'tippYearId'),
                Input::intOrNull($request->jsonBody(), 'successorId')
            ))->toArray()
        );
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params): JsonResponse
    {
        return JsonResponse::ok(
            $this->tippYears->handle(new GetTippYearsQuery($request->queryParam('status')))->toArray()
        );
    }

    /**
     * B-10
     *
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->createTippYear->handle(new CreateTippYearCommand(
                Input::string($body, 'name'),
                Input::date($body, 'startDate'),
                Input::date($body, 'endDate'),
                Input::float($body, 'ticketCostPerRow'),
                // Optional: a syndicate that is not charged a
                // Bearbeitungsentgelt leaves both at zero.
                Input::optionalFloat($body, 'processingFeeSingleWeek') ?? 0.0,
                Input::optionalFloat($body, 'processingFeeMultiWeek') ?? 0.0
            ))->toArray()
        );
    }

    /** @param array<string, string> $params */
    public function listBetPeriods(Request $request, array $params): JsonResponse
    {
        return JsonResponse::ok(
            $this->betPeriods->handle(
                new GetBetPeriodsQuery(Input::pathInt($params, 'tippYearId'))
            )->toArray()
        );
    }

    /**
     * B-14
     *
     * @param array<string, string> $params
     */
    public function createBetPeriod(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->createBetPeriod->handle(new CreateBetPeriodCommand(
                Input::pathInt($params, 'tippYearId'),
                Input::string($body, 'name'),
                Input::date($body, 'startDate'),
                Input::date($body, 'endDate'),
                Input::optionalInt($body, 'sequence')
            ))->toArray()
        );
    }

    /**
     * B-11
     *
     * @param array<string, string> $params
     */
    public function addMember(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->addMember->handle(new AddMemberCommand(
                Input::pathInt($params, 'tippYearId'),
                Input::int($body, 'participantId'),
                Input::optionalDateTime($body, 'joinedAt')
            ))->toArray()
        );
    }

    /**
     * B-12
     *
     * @param array<string, string> $params
     */
    public function submitTicket(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->submitTicket->handle(new SubmitTicketCommand(
                Input::pathInt($params, 'tippYearId'),
                Input::date($body, 'periodStart'),
                Input::int($body, 'durationWeeks'),
                Input::string($body, 'drawDays'),
                Input::optionalInt($body, 'superzahl'),
                Input::optionalString($body, 'lotteryReference')
            ))->toArray()
        );
    }

    /**
     * B-13: who gets what, and who gets less because of an open fee - before
     * it is booked and after.
     *
     * @param array<string, string> $params
     */
    public function payout(Request $request, array $params): JsonResponse
    {
        return JsonResponse::ok(
            $this->payout->handle(new GetPayoutQuery(Input::pathInt($params, 'tippYearId')))->toArray()
        );
    }

    /**
     * B-13
     *
     * @param array<string, string> $params
     */
    public function distributePayout(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->distributePayout->handle(new DistributePayoutCommand(
                Input::pathInt($params, 'tippYearId'),
                // Defaults to false: an unconfirmed distribution must be
                // refused, never assumed.
                Input::bool($body, 'confirm', false),
                Input::optionalString($body, 'note'),
                $this->bookedBy($request)
            ))->toArray()
        );
    }

    /**
     * B-29
     *
     * @param array<string, string> $params
     */
    public function correctPayout(Request $request, array $params): JsonResponse
    {
        $body = $request->jsonBody();

        return JsonResponse::accepted(
            $this->correctPayout->handle(new CorrectPayoutCommand(
                Input::pathInt($params, 'tippYearId'),
                Input::string($body, 'reason'),
                $this->correctedDraws($body),
                $this->bookedBy($request),
                $this->unbookedPayments($body)
            ))->toArray()
        );
    }

    /**
     * The draws whose winnings were wrong, each in the shape B-09 takes.
     *
     * None at all is a request of its own: work the shares out again.
     *
     * @param array<string, mixed> $body
     *
     * @return list<RecordDrawWinningsCommand>
     */
    private function correctedDraws(array $body): array
    {
        $raw = $body['draws'] ?? [];

        if (!is_array($raw)) {
            throw new InvalidInputException('draws must be an array');
        }

        $draws = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new InvalidInputException('Each draw must be an object');
            }

            /** @var array<string, mixed> $entry */
            $draws[] = new RecordDrawWinningsCommand(
                Input::int($entry, 'drawId'),
                Input::optionalFloat($entry, 'totalAmount'),
                WinningsInput::classes($entry)
            );
        }

        return $draws;
    }

    /**
     * The fees that had been paid before the distribution took them off.
     *
     * The day is required: that the money was there in time is the claim, and
     * an entry without it would not make one.
     *
     * @param array<string, mixed> $body
     *
     * @return list<UnbookedPayment>
     */
    private function unbookedPayments(array $body): array
    {
        $raw = $body['payments'] ?? [];

        if (!is_array($raw)) {
            throw new InvalidInputException('payments must be an array');
        }

        $payments = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new InvalidInputException('Each payment must be an object');
            }

            /** @var array<string, mixed> $entry */
            $payments[] = new UnbookedPayment(Input::int($entry, 'feeId'), Input::date($entry, 'paidAt'));
        }

        return $payments;
    }

    /**
     * Who booked it, taken from the token rather than the body - the client
     * must not get to name someone else as the one who signed off.
     */
    private function bookedBy(Request $request): ?string
    {
        $username = $request->attribute('username');

        if (is_string($username) && $username !== '') {
            return $username;
        }

        return Authorization::isAdmin($request) ? 'admin' : null;
    }
}
