<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Http\Middleware\WrapInTransaction;
use App\Support\Database\TransactionTry;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Commits an API write's transaction from inside the operation, for a call out that must find what the
 * operation wrote already saved (docs/design.md HW-4): the send of a key to a piece of hardware, which checks
 * the key at once by calling the server back on a connection of its own, where a key still inside an open
 * transaction is not there to find. Whatever the operation does after it runs outside any transaction, and a
 * write it makes then opens a transaction of its own.
 *
 * Only an operation that keeps no answer to an idempotency key uses it, since that answer is kept in the same
 * transaction, and only once every refusal it can give before the call out has been given, since a refusal
 * after it no longer undoes what was saved. The try is marked, so it is never run again, and the transaction
 * step answers with what the operation answers, neither committing nor rolling back ({@see WrapInTransaction}).
 */
final readonly class CommitBeforeCallOut
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database. Its default connection is asked at each call.
     * @param  TransactionTry  $tries  The try open now, marked as committed by the operation.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TransactionTry $tries,
    ) {}

    /**
     * Commit the transaction the transaction step opened for this call.
     *
     * @throws \LogicException When no try of an API write is open, the transaction is not the step's alone, or the
     *                         call's input names an id of none ({@see TransactionTry::assertMayCallOut()}).
     */
    public function commit(): void
    {
        $this->tries->assertMayCallOut();
        $connection = $this->connections->connection();
        if ($this->tries->number() === 0 || $connection->transactionLevel() !== 1) {
            throw new \LogicException('Only the transaction the transaction step opened for an API write is committed before a call out.');
        }
        $this->tries->markCommitted();
        $connection->commit();
    }
}
