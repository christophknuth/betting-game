<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\Persistence;

use BettingGame\Domain\Repository\ParticipantContactRepositoryInterface;
use BettingGame\Domain\ValueObject\EmailAddress;
use BettingGame\Support\Row;

final class ParticipantContactRepository implements ParticipantContactRepositoryInterface
{
    public function __construct(private Db $db)
    {
    }

    public function emails(): array
    {
        $emails = [];

        foreach ($this->db->fetchAll('SELECT participant_id, email FROM participant_contact') as $row) {
            $emails[Row::int($row, 'participant_id')] = Row::string($row, 'email');
        }

        return $emails;
    }

    public function emailOf(int $participantId): ?EmailAddress
    {
        $row = $this->db->fetchOne(
            'SELECT email FROM participant_contact WHERE participant_id = ?',
            [$participantId]
        );

        return $row === null ? null : new EmailAddress(Row::string($row, 'email'));
    }

    public function saveEmail(int $participantId, ?EmailAddress $email): void
    {
        // The row goes, rather than staying with an empty address: what is left
        // of somebody who wants no mail should be nothing.
        if ($email === null) {
            $this->db->execute('DELETE FROM participant_contact WHERE participant_id = ?', [$participantId]);

            return;
        }

        $this->db->execute(
            'INSERT INTO participant_contact (participant_id, email) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE email = VALUES(email)',
            [$participantId, $email->value()]
        );
    }
}
