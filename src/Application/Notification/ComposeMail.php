<?php

declare(strict_types=1);

namespace BettingGame\Application\Notification;

use BettingGame\Domain\Repository\FeeRepositoryInterface;
use BettingGame\Domain\Repository\NotificationRepositoryInterface;
use BettingGame\Domain\Repository\ParticipantContactRepositoryInterface;
use BettingGame\Domain\Repository\ParticipantRepositoryInterface;
use BettingGame\Domain\Repository\TicketRepositoryInterface;
use BettingGame\Domain\ValueObject\EmailAddress;
use DateTimeImmutable;
use RuntimeException;

/**
 * B-34: what a mail says, and to whom.
 *
 * Composed when it goes out and from what is true then. Null means that it is
 * not worth sending any more - the fee is paid, the registration decided - or
 * that nobody is there to get it.
 *
 * In German, like everything the syndicate reads.
 */
final class ComposeMail
{
    private const OPT_OUT = 'Du möchtest keine E-Mails mehr bekommen? Sag dem Administrator Bescheid, '
        . 'er löscht deine Adresse.';

    public function __construct(
        private ParticipantRepositoryInterface $participants,
        private ParticipantContactRepositoryInterface $contacts,
        private FeeRepositoryInterface $fees,
        private TicketRepositoryInterface $tickets,
        private MailSettings $settings
    ) {
    }

    public function compose(string $kind, int $reference): ?Mail
    {
        return match ($kind) {
            NotificationRepositoryInterface::REGISTRATION_RECEIVED => $this->registrationReceived($reference),
            NotificationRepositoryInterface::REGISTRATION_APPROVED => $this->registrationApproved($reference),
            NotificationRepositoryInterface::FEE_CHARGED => $this->feeCharged($reference),
            default => throw new RuntimeException("Unknown kind of notification: $kind"),
        };
    }

    private function registrationReceived(int $participantId): ?Mail
    {
        $participant = $this->participants->findParticipant($participantId);
        $to = $this->administrators();

        if ($participant === null || !$participant->status()->isPending() || $to === []) {
            return null;
        }

        return new Mail($to, "Neue Anmeldung: {$participant->displayName()}", $this->text([
            "{$participant->displayName()} möchte bei der Tippgemeinschaft mitspielen.",
            $this->link('Annehmen oder ablehnen', '/admin/participants'),
        ]));
    }

    private function registrationApproved(int $participantId): ?Mail
    {
        $participant = $this->participants->findParticipant($participantId);
        $to = $this->contacts->emailOf($participantId);

        if ($participant === null || !$participant->isActive() || $to === null) {
            return null;
        }

        return new Mail([$to], 'Du bist dabei', $this->text([
            "Hallo {$participant->displayName()},",
            'deine Anmeldung bei der Tippgemeinschaft ist angenommen.',
            $this->link('Zur Tippgemeinschaft', ''),
            self::OPT_OUT,
        ]));
    }

    private function feeCharged(int $feeId): ?Mail
    {
        $fee = $this->fees->find($feeId);

        if ($fee === null || !$fee->isOpen()) {
            return null;
        }

        $participant = $this->participants->findParticipant($fee->participantId());
        $to = $this->contacts->emailOf($fee->participantId());
        $ticket = $this->tickets->find($fee->ticketId());

        if ($participant === null || $to === null || $ticket === null) {
            return null;
        }

        // What is left to pay, see FeeBalance: a corrected ticket can leave a
        // fee open that has been paid in part (B-31)
        $amount = number_format($fee->amount() - $fee->paidAmount(), 2, ',', '.') . ' €';

        return new Mail([$to], "Neue Gebühr: $amount", $this->text([
            "Hallo {$participant->displayName()},",
            sprintf(
                "für den Tippschein vom %s bis %s ist deine Gebühr fällig.\n\nBetrag: %s\nZu zahlen bis: %s",
                self::date($ticket->periodStart()),
                self::date($ticket->periodEnd()),
                $amount,
                self::date($fee->dueDate())
            ),
            $this->link('Deine Gebühren', '/fees'),
            self::OPT_OUT,
        ]));
    }

    /** @return list<EmailAddress> */
    private function administrators(): array
    {
        return array_map(
            static fn (string $address): EmailAddress => new EmailAddress($address),
            array_values(array_filter(
                explode(',', $this->settings->administrators),
                static fn (string $address): bool => trim($address) !== ''
            ))
        );
    }

    /** @param list<string|null> $paragraphs */
    private function text(array $paragraphs): string
    {
        return implode("\n\n", array_filter($paragraphs, static fn (?string $p): bool => $p !== null)) . "\n";
    }

    /** Without an address to link to the sentence stands on its own. */
    private function link(string $label, string $path): ?string
    {
        $url = $this->settings->appUrl;

        return $url === null ? null : "$label:\n" . rtrim($url, '/') . $path;
    }

    private static function date(DateTimeImmutable $day): string
    {
        return $day->format('d.m.Y');
    }
}
