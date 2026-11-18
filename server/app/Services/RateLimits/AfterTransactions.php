<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Where a count of the rate limits is written (docs/design.md SEC-7, SEC-28): never inside a transaction,
 * and once.
 *
 * A count is a fact of a call that was made, so it stands whatever becomes of the transaction it was
 * asked in: a refused call rolls its operation back, and the count must stay. And a count written inside
 * a transaction and written again after its rollback is right only on a store the rollback reaches; on
 * any other (the cache's array store, a store of its own) it is counted twice. So a write asked for
 * outside any transaction runs at once, and one asked for inside runs once the outermost transaction
 * has ended, committed or rolled back, and only then. What a call is answered is read before, from the
 * counts as they stand. A count of something made ({@see runOnceCommitted()}) is written only once the
 * transaction that made it commits.
 */
final readonly class AfterTransactions
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database whose transactions are waited for.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Write now when no transaction is open, or else once the outermost one has ended.
     *
     * @param  \Closure(): void  $write  The write.
     *
     * @throws \LogicException When the default connection is not one of Laravel's.
     */
    public function run(\Closure $write): void
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof Connection) {
            throw new \LogicException('A count waits for the transactions of one of Laravel\'s connections.');
        }
        if ($connection->transactionLevel() === 0) {
            $write();

            return;
        }
        $this->await($connection, $write, new \ArrayObject(['done' => false]));
    }

    /**
     * Write now when no transaction is open, or else once the outermost one commits, and never where it is
     * rolled back: for a count of something made, which a rollback unmakes.
     *
     * @param  \Closure(): void  $write  The write.
     *
     * @throws \LogicException When the default connection is not one of Laravel's.
     */
    public function runOnceCommitted(\Closure $write): void
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof Connection) {
            throw new \LogicException('A count waits for the transactions of one of Laravel\'s connections.');
        }
        if ($connection->transactionLevel() === 0) {
            $write();

            return;
        }
        // Laravel runs it once the outermost transaction commits, and drops it with a rollback of any.
        $connection->afterCommit($write);
    }

    /**
     * Run a write when the transaction open now ends, or wait again for the one around it.
     *
     * @param  Connection  $connection  The connection.
     * @param  \Closure(): void  $write  The write.
     * @param  \ArrayObject<string, bool>  $state  Whether it ran, shared by both ends so it runs once.
     */
    private function await(Connection $connection, \Closure $write, \ArrayObject $state): void
    {
        $ended = function () use ($connection, $write, $state): void {
            if ($state['done']) {
                return;
            }
            if ($connection->transactionLevel() > 0) {
                $this->await($connection, $write, $state);

                return;
            }
            $state['done'] = true;
            $write();
        };
        $connection->afterCommit($ended);
        $connection->afterRollBack($ended);
    }
}
