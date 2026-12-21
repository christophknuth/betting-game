<?php

declare(strict_types=1);

namespace BettingGame\Application\Command;

/**
 * One command, one commit.
 *
 * A repository already saves its aggregate atomically - events and projection
 * together. That is not enough for a command that writes several of them:
 * submitting a ticket also charges a fee per participant, and with a commit
 * after each save a failure halfway left a ticket behind that only some of its
 * participants were billed for. Handing it in again was refused, because the
 * period was taken, and nothing else could add the missing fees.
 *
 * An interface rather than a PDO call in the handler, because the application
 * layer decides *what* belongs together and not how a database is told so.
 *
 * It belongs to the handlers and not to the Kernel: which writes belong
 * together is a property of the use case, and it has to hold for a caller that
 * does not arrive over HTTP as well.
 */
interface Transaction
{
    /**
     * Everything `$work` writes lands together, or none of it does.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(callable $work): mixed;
}
