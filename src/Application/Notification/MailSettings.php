<?php

declare(strict_types=1);

namespace BettingGame\Application\Notification;

/**
 * B-34: what the mails need to know about this installation.
 *
 * Taken as it was configured and read by whoever composes a mail. What is wrong
 * with it is then a mail that did not go out, and not a clock that cannot start.
 */
final class MailSettings
{
    /**
     * @param string      $administrators who hears of a registration, separated by commas
     * @param string|null $appUrl         where the application is, for the links
     */
    public function __construct(
        public readonly string $administrators,
        public readonly ?string $appUrl
    ) {
    }
}
