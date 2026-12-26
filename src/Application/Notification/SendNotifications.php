<?php

declare(strict_types=1);

namespace BettingGame\Application\Notification;

use BettingGame\Domain\Repository\NotificationRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * B-34: sends the mails that are waiting.
 *
 * It runs right after the request that caused them, and with every run of the
 * clock for the ones that did not get through. A mail that fails is therefore
 * tried again with the next mail or the next night, whichever comes first.
 *
 * The database decides that a mail goes out once: only one run sends at a time.
 * The one gap is a run that dies between handing a mail over and writing that
 * down. That mail goes out twice, which beats not at all.
 */
final class SendNotifications
{
    private const MAX_ATTEMPTS = 5;

    /** This many in a row, and it is the server and not the address. */
    private const GIVE_UP_AFTER = 3;

    public function __construct(
        private NotificationRepositoryInterface $notifications,
        private ComposeMail $compose,
        private Mailer $mailer,
        private LoggerInterface $logger
    ) {
    }

    /** Returns what happened, in a sentence, or null when nothing was waiting. */
    public function run(): ?string
    {
        $count = [
            NotificationRepositoryInterface::SENT => 0,
            NotificationRepositoryInterface::SKIPPED => 0,
            NotificationRepositoryInterface::WAITING => 0,
            NotificationRepositoryInterface::FAILED => 0,
        ];

        $this->notifications->exclusively(function () use (&$count): void {
            $tried = [];
            $inARow = 0;

            while ($inARow < self::GIVE_UP_AFTER) {
                $next = $this->notifications->nextWaiting($tried);

                if ($next === null) {
                    return;
                }

                $status = $this->attempt($next);
                $this->notifications->recordAttempt($next['id'], $status);

                $tried[] = $next['id'];
                $count[$status]++;
                $inARow = match ($status) {
                    NotificationRepositoryInterface::SENT => 0,
                    // Never got as far as the server
                    NotificationRepositoryInterface::SKIPPED => $inARow,
                    default => $inARow + 1,
                };
            }
        });

        return array_sum($count) === 0 ? null : sprintf(
            'Mails: %d sent, %d not needed, %d to be tried again, %d given up',
            ...array_values($count)
        );
    }

    /**
     * @param array{id: int, kind: string, reference: int, attempts: int} $notification
     *
     * @return 'waiting'|'sent'|'skipped'|'failed' what has become of it
     */
    private function attempt(array $notification): string
    {
        try {
            $mail = $this->compose->compose($notification['kind'], $notification['reference']);

            if ($mail === null) {
                return NotificationRepositoryInterface::SKIPPED;
            }

            $this->mailer->send($mail);

            return NotificationRepositoryInterface::SENT;
        } catch (Throwable $e) {
            $attempt = $notification['attempts'] + 1;
            $givenUp = $attempt >= self::MAX_ATTEMPTS;

            $this->logger->log($givenUp ? 'error' : 'warning', $givenUp ? 'Mail given up' : 'Mail not sent', [
                'notificationId' => $notification['id'],
                'kind' => $notification['kind'],
                'reference' => $notification['reference'],
                'attempt' => $attempt,
                // A mail server likes to repeat the address it refuses, and an
                // address belongs into no log (B-33)
                'reason' => preg_replace('/[^\s<>"]+@[^\s<>"]+/', '(address)', $e->getMessage()),
                'exception' => $e::class,
            ]);

            return $givenUp ? NotificationRepositoryInterface::FAILED : NotificationRepositoryInterface::WAITING;
        }
    }
}
