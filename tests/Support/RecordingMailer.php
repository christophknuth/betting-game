<?php

declare(strict_types=1);

namespace BettingGame\Tests\Support;

use BettingGame\Application\Notification\Mail;
use BettingGame\Application\Notification\Mailer;
use BettingGame\Domain\ValueObject\EmailAddress;
use RuntimeException;

/** Stands in for the mail server: keeps what is sent, and refuses on request. */
final class RecordingMailer implements Mailer
{
    /** @var list<Mail> */
    public array $sent = [];

    /** How often anything was handed over, taken or not */
    public int $asked = 0;

    /** @var list<string> addresses it does not take, `*` for none at all */
    public array $refuses = [];

    public function send(Mail $mail): void
    {
        $this->asked++;

        foreach ($mail->to as $to) {
            if (in_array($to->value(), $this->refuses, true) || $this->refuses === ['*']) {
                throw new RuntimeException("550 5.1.1 <{$to->value()}>: user unknown");
            }
        }

        $this->sent[] = $mail;
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $recipients = [];

        foreach ($this->sent as $mail) {
            array_push($recipients, ...array_map(static fn (EmailAddress $to): string => $to->value(), $mail->to));
        }

        return $recipients;
    }
}
