<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

/** B-33: the administrator enters, changes or removes a participant's address. */
final class SetParticipantEmailCommand
{
    /** @param string|null $email null removes the address */
    public function __construct(
        public readonly int $participantId,
        public readonly ?string $email
    ) {
    }
}
