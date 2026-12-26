<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

use BettingGame\Domain\Exception\EntityNotFoundException;
use BettingGame\Domain\Repository\ParticipantContactRepositoryInterface;
use BettingGame\Domain\Repository\ParticipantRepositoryInterface;
use BettingGame\Domain\ValueObject\EmailAddress;

/**
 * B-33: where a participant is written to.
 *
 * The one command that records no event, see
 * ParticipantContactRepositoryInterface. For the same reason its answer does
 * not name the address: the answer is kept in the command log. What stays there
 * is who changed the address of whom, and when.
 *
 * Setting the address somebody already has is not refused as it is for a name.
 * There is no history here that an empty change would clutter.
 */
final class SetParticipantEmailHandler
{
    public function __construct(
        private ParticipantRepositoryInterface $participants,
        private ParticipantContactRepositoryInterface $contacts
    ) {
    }

    public function handle(SetParticipantEmailCommand $command): CommandResult
    {
        $email = $command->email === null ? null : new EmailAddress($command->email);

        if (!$this->participants->exists($command->participantId)) {
            throw new EntityNotFoundException(
                "Participant {$command->participantId} does not exist"
            );
        }

        $this->contacts->saveEmail($command->participantId, $email);

        return CommandResult::accepted(
            $command->participantId,
            sprintf(
                'Email address of participant %d %s',
                $command->participantId,
                $email === null ? 'removed' : 'saved'
            )
        );
    }
}
