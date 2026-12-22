<?php

declare(strict_types=1);

namespace BettingGame\Domain\Repository;

use BettingGame\Domain\Event\DomainEvent;

/**
 * An event together with where it sits in the store.
 *
 * A DomainEvent on its own carries no position: it does not know whether it is
 * the third event of its stream or the ten-thousandth overall. Both numbers are
 * what operations needs - the version for an aggregate's history, the global
 * position for telling a projection how far it has caught up.
 *
 * Who issued the command behind it belongs here for the same reason: it is a
 * circumstance of the writing. Null for events from before it was recorded, and
 * for those no command wrote.
 */
final class RecordedEvent
{
    public function __construct(
        public readonly int $position,
        public readonly int $version,
        public readonly DomainEvent $event,
        public readonly ?string $issuedBy = null
    ) {
    }
}
