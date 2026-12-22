<?php

declare(strict_types=1);

namespace BettingGame\Application\Query;

use BettingGame\Domain\Exception\BusinessRuleViolationException;
use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Model\TippYear;
use BettingGame\Domain\Repository\DrawRepositoryInterface;
use BettingGame\Domain\Repository\ParticipantRepositoryInterface;
use BettingGame\Domain\Repository\TippYearRepositoryInterface;
use BettingGame\Domain\ValueObject\PayoutShares;
use BettingGame\Support\Row;
use DateTimeImmutable;

/**
 * What a distribution comes to, person by person.
 *
 * Before it is booked this is the preview: who gets what, who still owes
 * something and is paid less for it, and what the year is waiting for. That a
 * share is about to be cut has to be on the administrator's screen before the
 * button is pressed, not in the participant's inbox after it.
 *
 * Once it is booked, it is what was booked. A fee paid since then changes
 * nothing here until the distribution is corrected (B-29).
 *
 * @phpstan-import-type Share from PayoutShares
 */
final class GetPayoutHandler
{
    public function __construct(
        private TippYearRepositoryInterface $tippYears,
        private DrawRepositoryInterface $draws,
        private ParticipantRepositoryInterface $participants
    ) {
    }

    public function handle(GetPayoutQuery $query, ?DateTimeImmutable $today = null): QueryResult
    {
        $tippYear = $this->tippYears->find($query->tippYearId);

        if ($tippYear === null) {
            throw new EntityNotFoundException("Tipp year {$query->tippYearId} does not exist");
        }

        $payout = $this->tippYears->findPayout($tippYear->id());
        $missingDraws = $payout === null ? $this->draws->drawDaysWithoutWinnings($tippYear->id()) : [];
        $lastDrawIsOver = $tippYear->lastDrawIsOver($today ?? new DateTimeImmutable());
        $shares = $payout === null
            ? $this->expectedShares($tippYear)
            : $this->tippYears->payoutSharesOf($tippYear->id());

        $result = [];
        $withheldCents = 0;
        $creditedCents = 0;
        $payoutCents = 0;

        foreach ($shares as $share) {
            $participant = $this->participants->findParticipant($share['participant_id']);
            // In cents: 80.00 - 60.80 is 19.200000000000003 as floats
            $amountCents = (int) round($share['amount'] * 100);
            $credited = (int) round($share['credited_fees'] * 100);
            $withheld = (int) round($share['gross_amount'] * 100) + $credited - $amountCents;
            $withheldCents += $withheld;
            $creditedCents += $credited;
            $payoutCents += $amountCents;

            $result[] = [
                'participantId' => $share['participant_id'],
                'displayName' => $participant?->displayName()->value(),
                'isActive' => $participant?->isActive() ?? false,
                'grossAmount' => $share['gross_amount'],
                'outstandingFees' => $share['outstanding_fees'],
                'creditedFees' => $share['credited_fees'],
                'withheld' => (float) $withheld / 100,
                'amount' => $share['amount'],
            ];
        }

        return new QueryResult([
            'tippYearId' => $tippYear->id(),
            'distributed' => $payout !== null,
            'distributedAt' => $payout === null ? null : Row::nullableString($payout, 'distributed_at'),
            'bookedBy' => $payout === null ? null : Row::nullableString($payout, 'booked_by'),
            'note' => $payout === null ? null : Row::nullableString($payout, 'note'),
            // Whether the draws allow it. That the year has to be closed as
            // well is its status, and that is on the page already.
            'ready' => $payout === null && $lastDrawIsOver && $missingDraws === [],
            'lastDrawDay' => $tippYear->lastDrawDay()?->format('Y-m-d'),
            'lastDrawIsOver' => $lastDrawIsOver,
            'missingDraws' => $missingDraws,
            'totalWinnings' => $payout === null
                ? $this->draws->totalWinnings($tippYear->id())
                : Row::float($payout, 'total_winnings'),
            'totalWithheld' => (float) $withheldCents / 100,
            'totalCredited' => (float) $creditedCents / 100,
            'totalPayout' => (float) $payoutCents / 100,
            'shares' => $result,
        ]);
    }

    /** @return list<Share> */
    private function expectedShares(TippYear $tippYear): array
    {
        try {
            return PayoutShares::of(
                $this->draws->winningsPerTicket($tippYear->id()),
                $this->tippYears->payoutMembers($tippYear->id())
            )->shares();
        } catch (BusinessRuleViolationException) {
            // Stops the booking, where somebody has to act on it. A preview
            // that fails would hide everything else there is to see.
            return [];
        }
    }
}
