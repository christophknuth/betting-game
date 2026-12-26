<?php

declare(strict_types=1);

namespace BettingGame\Domain\Repository;

use BettingGame\Domain\ValueObject\EmailAddress;

/**
 * B-33: the addresses participants are written to.
 *
 * Beside the event log on purpose. That log is immutable, and an address has to
 * be gone for good once somebody asks for it. It is no part of the participant
 * aggregate either, so a rebuild of the read models leaves it alone.
 *
 * No address means no mail, which makes removing it the way to opt out.
 */
interface ParticipantContactRepositoryInterface
{
    /** @return array<int, string> participant id => address, only those that have one */
    public function emails(): array;

    public function emailOf(int $participantId): ?EmailAddress;

    /** @param EmailAddress|null $email null removes the one there is */
    public function saveEmail(int $participantId, ?EmailAddress $email): void;
}
