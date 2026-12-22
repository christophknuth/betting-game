<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

/**
 * The command being executed right now, and who issued it.
 *
 * An event has to name what caused it, and the place that knows - the Kernel,
 * which logs the command - is four calls away from the one that writes the
 * event. Handing both facts through every handler, aggregate and repository
 * would put them into signatures that have no use for them. They are the
 * circumstances of a write and not part of it, so the event store asks here.
 *
 * Empty outside a command. A caller that does not come over HTTP - the
 * scheduled run of B-20 - announces itself the same way, which is what tells
 * its events from an administrator's.
 */
final class CommandContext
{
    private ?string $commandId = null;
    private ?string $issuedBy = null;

    public function begin(string $commandId, string $issuedBy): void
    {
        $this->commandId = $commandId;
        $this->issuedBy = $issuedBy;
    }

    public function end(): void
    {
        $this->commandId = null;
        $this->issuedBy = null;
    }

    public function commandId(): ?string
    {
        return $this->commandId;
    }

    public function issuedBy(): ?string
    {
        return $this->issuedBy;
    }
}
