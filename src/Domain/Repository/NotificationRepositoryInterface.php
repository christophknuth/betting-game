<?php

declare(strict_types=1);

namespace BettingGame\Domain\Repository;

/**
 * B-34: which mails are still to be sent, and which are done with.
 *
 * It holds neither text nor address, only what a mail is about. Both are looked
 * up when it goes out, so a mail that had to wait says what is true by then,
 * and an address that was removed in the meantime is not written to.
 *
 * Beside the event log, like the addresses: a rebuild of the read models must
 * not send anything a second time.
 */
interface NotificationRepositoryInterface
{
    /** The reference is a participant */
    public const REGISTRATION_RECEIVED = 'registration_received';
    public const REGISTRATION_APPROVED = 'registration_approved';
    /** The reference is a fee */
    public const FEE_CHARGED = 'fee_charged';

    public const WAITING = 'waiting';
    public const SENT = 'sent';
    /** There was nothing to say any more, or nobody to say it to */
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    /** Once per kind and reference; a second time changes nothing. */
    public function add(string $kind, int $reference): void;

    /**
     * The one to try next: whatever has failed least often, then the oldest.
     *
     * @param list<int> $except the ones this run has tried already
     *
     * @return array{id: int, kind: string, reference: int, attempts: int}|null
     */
    public function nextWaiting(array $except): ?array;

    /** @param self::WAITING|self::SENT|self::SKIPPED|self::FAILED $status */
    public function recordAttempt(int $id, string $status): void;

    /**
     * Runs the work while nobody else is sending, or not at all.
     *
     * @param callable(): void $work
     *
     * @return bool false when somebody else is at it
     */
    public function exclusively(callable $work): bool;
}
