<?php

declare(strict_types=1);

namespace BettingGame\Domain\Model;

use BettingGame\Domain\Event\FeeCharged;
use BettingGame\Domain\Event\FeeCorrected;
use BettingGame\Domain\Event\FeePaymentRecorded;
use BettingGame\Domain\Exception\BusinessRuleViolationException;
use DateTimeImmutable;

/**
 * What one participant owes for one ticket.
 *
 * A fee comes into existence with the ticket - the ticket cost split evenly
 * across the rows on it - and is due during the period the ticket covers.
 *
 * Only the administrator books payments, so the aggregate does not care who is
 * calling; it only guards that a fee is not settled twice, because that would
 * put the same money into the books two times.
 *
 * There are three ways out of `open`: paid, waived, or `offset` - taken off
 * the share of the yearly distribution, which ends every open payment.
 */
final class Fee
{
    use RecordsEvents;

    public const OPEN = 'open';
    public const PAID = 'paid';
    public const WAIVED = 'waived';
    public const OFFSET = 'offset';

    private function __construct(
        private int $id,
        private int $participantId,
        private int $ticketId,
        private float $amount,
        private DateTimeImmutable $dueDate,
        private string $status,
        private ?DateTimeImmutable $paidAt,
        private ?string $paymentMethod,
        private ?string $bookedBy,
        private ?string $note,
        private float $paidAmount = 0.0
    ) {
    }

    public static function charge(
        int $id,
        int $participantId,
        int $ticketId,
        float $amount,
        DateTimeImmutable $dueDate
    ): self {
        if ($amount <= 0.0) {
            throw new BusinessRuleViolationException('A fee must be a positive amount');
        }

        $fee = new self(
            $id,
            $participantId,
            $ticketId,
            round($amount, 2),
            $dueDate,
            self::OPEN,
            null,
            null,
            null,
            null
        );

        $fee->recordEvent(new FeeCharged(
            (string) $id,
            $participantId,
            $ticketId,
            round($amount, 2),
            $dueDate->format('Y-m-d')
        ));

        return $fee;
    }

    /**
     * Rehydrates from the read model without recording events.
     */
    public static function fromProjection(
        int $id,
        int $participantId,
        int $ticketId,
        float $amount,
        DateTimeImmutable $dueDate,
        string $status,
        ?DateTimeImmutable $paidAt,
        ?string $paymentMethod,
        ?string $bookedBy,
        ?string $note,
        int $version,
        float $paidAmount = 0.0
    ): self {
        $fee = new self(
            $id,
            $participantId,
            $ticketId,
            $amount,
            $dueDate,
            $status,
            $paidAt,
            $paymentMethod,
            $bookedBy,
            $note,
            $paidAmount
        );
        $fee->markCommitted($version);

        return $fee;
    }

    /**
     * Books the payment. The administrator supplies the date, because money
     * usually arrives before anyone gets around to recording it.
     */
    public function markPaid(
        ?string $paymentMethod = null,
        ?string $bookedBy = null,
        ?DateTimeImmutable $paidAt = null,
        ?string $note = null
    ): void {
        $this->settle(self::PAID, $paidAt ?? new DateTimeImmutable(), $paymentMethod, $bookedBy, $note);
    }

    /**
     * Writes the fee off. A waiver needs a reason - it is a decision, not a fact.
     */
    public function waive(string $reason, ?string $bookedBy = null): void
    {
        if (trim($reason) === '') {
            throw new BusinessRuleViolationException('Waiving a fee requires a reason');
        }

        $this->settle(self::WAIVED, null, null, $bookedBy, trim($reason));
    }

    /**
     * B-13: taken off the participant's share, and with that as good as paid.
     */
    public function settleWithDistribution(DateTimeImmutable $at, ?string $bookedBy = null): void
    {
        $this->settle(self::OFFSET, $at, null, $bookedBy, null);
    }

    /**
     * B-29: it had been paid all along, only nobody had booked it.
     *
     * The one way out of a settled state, because the settlement itself was
     * the mistake. Only for a payment made before it: after a distribution
     * there is nothing left to pay.
     */
    public function correctToPaid(DateTimeImmutable $paidAt, ?string $bookedBy = null): void
    {
        if ($this->status !== self::OFFSET || $this->paidAt === null) {
            throw new BusinessRuleViolationException(
                sprintf('Fee %d was not taken off a share, there is nothing to correct', $this->id)
            );
        }

        if ($paidAt->setTime(0, 0) > $this->paidAt->setTime(0, 0)) {
            throw new BusinessRuleViolationException(sprintf(
                'The distribution settled this fee on %s, a payment on %s is too late for it',
                $this->paidAt->format('Y-m-d'),
                $paidAt->format('Y-m-d')
            ));
        }

        $this->book(self::PAID, $paidAt, null, $bookedBy, null);
    }

    /**
     * B-31: the ticket was corrected, and it costs more or less than before.
     *
     * What has been paid stays paid. Does it no longer cover the amount, the
     * fee is open again for the rest; is it more than the amount, the surplus
     * is credited with the distribution (B-13). A waiver is about the fee and
     * not about a figure, so it stays one.
     */
    public function correct(float $amount, DateTimeImmutable $dueDate): void
    {
        $amount = round($amount, 2);

        if ($amount === $this->amount && $dueDate == $this->dueDate) {
            return;
        }

        if ($this->status === self::OFFSET) {
            throw new BusinessRuleViolationException('A fee that was settled with the distribution is final');
        }

        if ($this->status !== self::WAIVED) {
            $this->status = $this->paidAmount >= $amount ? self::PAID : self::OPEN;
        }

        $this->amount = $amount;
        $this->dueDate = $dueDate;
        $this->version++;

        $this->recordEvent(new FeeCorrected(
            (string) $this->id,
            $this->participantId,
            $amount,
            $this->paidAmount,
            $dueDate->format('Y-m-d'),
            $this->status
        ));
    }

    private function settle(
        string $status,
        ?DateTimeImmutable $paidAt,
        ?string $paymentMethod,
        ?string $bookedBy,
        ?string $note
    ): void {
        if ($this->status === self::OFFSET) {
            throw new BusinessRuleViolationException(
                'This fee was settled with the distribution. '
                . 'A payment made before that is entered by correcting the distribution.'
            );
        }

        if ($this->status !== self::OPEN) {
            throw new BusinessRuleViolationException(
                sprintf('This fee is already %s', $this->status)
            );
        }

        $this->book($status, $paidAt, $paymentMethod, $bookedBy, $note);
    }

    private function book(
        string $status,
        ?DateTimeImmutable $paidAt,
        ?string $paymentMethod,
        ?string $bookedBy,
        ?string $note
    ): void {
        $this->status = $status;
        // Whatever had come in before: paid means that nothing is missing
        $this->paidAmount = $status === self::PAID ? $this->amount : $this->paidAmount;
        $this->paidAt = $paidAt;
        $this->paymentMethod = $paymentMethod;
        $this->bookedBy = $bookedBy;
        $this->note = $note;
        $this->version++;

        $this->recordEvent(new FeePaymentRecorded(
            (string) $this->id,
            $this->participantId,
            $status,
            $paidAt?->format('Y-m-d H:i:s'),
            $paymentMethod,
            $bookedBy,
            $note
        ));
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function participantId(): int
    {
        return $this->participantId;
    }

    public function ticketId(): int
    {
        return $this->ticketId;
    }

    public function amount(): float
    {
        return $this->amount;
    }

    /** What has come in for it. After a correction (B-31) not always the amount. */
    public function paidAmount(): float
    {
        return $this->paidAmount;
    }

    public function dueDate(): DateTimeImmutable
    {
        return $this->dueDate;
    }

    public function status(): string
    {
        return $this->status;
    }

    /** When it was settled, by payment or with the distribution. */
    public function paidAt(): ?DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function paymentMethod(): ?string
    {
        return $this->paymentMethod;
    }

    public function bookedBy(): ?string
    {
        return $this->bookedBy;
    }

    public function note(): ?string
    {
        return $this->note;
    }
}
