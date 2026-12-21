<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\Persistence;

use BettingGame\Application\Command\Transaction;
use Throwable;

/**
 * The transaction every repository inside a command joins.
 *
 * It works because `EventSourcedRepository::transactionally()` and
 * `PdoEventStore::append()` only commit a transaction they opened themselves.
 * With this one already open they write into it and leave the commit to us -
 * on the same connection, which is why it takes the shared `Db`.
 */
final class PdoTransaction implements Transaction
{
    public function __construct(private Db $db)
    {
    }

    public function run(callable $work): mixed
    {
        $pdo = $this->db->pdo();

        // Already inside one: joining it is the only correct answer, since
        // committing here would publish half of what the outer one holds.
        $ownsTransaction = !$pdo->inTransaction();

        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $result = $work();

            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }
}
