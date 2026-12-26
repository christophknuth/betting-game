<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\Mail;

use BettingGame\Application\Notification\Mail;
use BettingGame\Application\Notification\Mailer;
use BettingGame\Domain\ValueObject\EmailAddress;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * B-34: hands a mail to the server MAIL_DSN names.
 *
 * The settings are read with the first mail and not before. What is wrong with
 * them is then a mail that did not go out, and not a clock that cannot start.
 */
final class SmtpMailer implements Mailer
{
    /** The caller has their answer by then, but the worker is still busy with it. */
    private const TIMEOUT_SECONDS = 10.0;

    private ?TransportInterface $transport = null;

    public function __construct(
        private string $dsn,
        private string $from
    ) {
    }

    public function send(Mail $mail): void
    {
        $message = (new Email())
            ->from(Address::create($this->from))
            ->to(...array_map(static fn (EmailAddress $to): string => $to->value(), $mail->to))
            ->subject($mail->subject)
            ->text($mail->text);

        // Keeps out-of-office replies away
        $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');

        // One transport for all of them, and with it one connection
        $this->transport ??= $this->connectTo($this->dsn);
        $this->transport->send($message);
    }

    private function connectTo(string $dsn): TransportInterface
    {
        $transport = Transport::fromDsn($dsn);
        $stream = $transport instanceof SmtpTransport ? $transport->getStream() : null;

        if ($stream instanceof SocketStream) {
            $stream->setTimeout(min($stream->getTimeout(), self::TIMEOUT_SECONDS));
        }

        return $transport;
    }
}
