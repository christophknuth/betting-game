<?php

declare(strict_types=1);

namespace BettingGame\Application\Notification;

use RuntimeException;

interface Mailer
{
    /** @throws RuntimeException when the mail did not go out */
    public function send(Mail $mail): void;
}
