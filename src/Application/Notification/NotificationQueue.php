<?php

declare(strict_types=1);

namespace BettingGame\Application\Notification;

use BettingGame\Domain\Repository\NotificationRepositoryInterface;

/**
 * B-34: where a handler says that somebody should hear about it.
 *
 * It writes the note in the handler's own transaction and sends nothing. A mail
 * cannot be taken back: sent from inside the transaction, it would announce a
 * fee that the rollback a moment later had never charged.
 *
 * With mail switched off nothing is noted at all. Switching it on later must
 * not send what has piled up since.
 */
final class NotificationQueue
{
    private bool $used = false;

    public function __construct(
        private NotificationRepositoryInterface $notifications,
        private bool $enabled
    ) {
    }

    public function registrationReceived(int $participantId): void
    {
        $this->add(NotificationRepositoryInterface::REGISTRATION_RECEIVED, $participantId);
    }

    public function registrationApproved(int $participantId): void
    {
        $this->add(NotificationRepositoryInterface::REGISTRATION_APPROVED, $participantId);
    }

    public function feeCharged(int $feeId): void
    {
        $this->add(NotificationRepositoryInterface::FEE_CHARGED, $feeId);
    }

    /** Whether there may be something to send. A rollback can have undone it. */
    public function wasUsed(): bool
    {
        return $this->used;
    }

    private function add(string $kind, int $reference): void
    {
        if (!$this->enabled) {
            return;
        }

        $this->notifications->add($kind, $reference);
        $this->used = true;
    }
}
