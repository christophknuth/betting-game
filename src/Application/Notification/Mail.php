<?php

declare(strict_types=1);

namespace BettingGame\Application\Notification;

use BettingGame\Domain\ValueObject\EmailAddress;

final class Mail
{
    /** @param non-empty-list<EmailAddress> $to */
    public function __construct(
        public readonly array $to,
        public readonly string $subject,
        public readonly string $text
    ) {
    }
}
