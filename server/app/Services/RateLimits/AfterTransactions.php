<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Support\Database\TransactionTry;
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
 *
 * A count waiting on the try of an API write that the transaction step rolls back to run again is dropped,
 * since the next try asks it again and would otherwise count the one call twice ({@see TransactionTry},
 * API-28). Anything else that waits for the transaction's end and must stand however many tries there are
 * waits with {@see runAfterEnd()}. Any other write marks the try as one never run again before it runs
 * ({@see TransactionTry::markUnrepeatable()}): it runs once the database has committed, or once a rollback
 * inside the commit has run what waited for it, and a try is run again only while its transaction is known to
 * have been rolled back whole by the step, with nothing done after.
 */
final readonly class AfterTransactions
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database whose transactions are waited for.
     * @param  TransactionTry  $tries  Whether the transaction ending is a try that will be run again.
     */
    public function __construct(private ConnectionResolverInterface $connections, private TransactionTry $tries) {}

    /**
     * Whether a transaction is open now, so a count asked for would wait for its end.
     *
     * @throws \LogicException When the default connection is not one of Laravel's.
     */
    public function transactionOpen(): bool
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof Connection) {
            throw new \LogicException('A count waits for the transactions of one of Laravel\'s connections.');
        }

        return $connection->transactionLevel() > 0;
    }

    /**
     * Write now when no transaction is open, or else once the outermost one has ended, unless it ends a try
     * that will be run again.
     *
     * @param  \Closure(): void  $write  The write.
     *
     * @throws \LogicException When the default connection is not one of Laravel's.
     */
    public function run(\Closure $write): void
    {
        $this->runOnceEnded($write, true);
    }

    /**
     * Run now when no transaction is open, or else once the outermost one has ended, a try run again
     * included: for what the next try does not ask again, such as an alert posted for a line logged.
     *
     * @param  \Closure(): void  $write  What to run.
     *
     * @throws \LogicException When the default connection is not one of Laravel's.
     */
    public function runAfterEnd(\Closure $write): void
    {
        $this->runOnceEnded($write, false);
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
        $connection->afterCommit(function () use ($write): void {
            $this->runCommitted($write);
        });
    }

    /**
     * Run a write once the database has committed: the try is not run again, whatever the write throws, and a
     * failure of the write is told to the try, so the call is answered as a failure after its commit and never
     * as one to send again.
     *
     * @param  \Closure(): void  $write  The write.
     *
     * @throws \Throwable What the write threw.
     */
    private function runCommitted(\Closure $write): void
    {
        $this->tries->markUnrepeatable();
        try {
            $write();
        } catch (\Throwable $failure) {
            $this->tries->markFailedAfterCommit();

            throw $failure;
        }
    }

    /**
     * Write now when no transaction is open, or else once the outermost one has ended.
     *
     * @param  \Closure(): void  $write  The write.
     * @param  bool  $droppedWhenRunAgain  Whether it is dropped where the end is a try that will be run again.
     *
     * @throws \LogicException When the default connection is not one of Laravel's.
     */
    private function runOnceEnded(\Closure $write, bool $droppedWhenRunAgain): void
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof Connection) {
            throw new \LogicException('A count waits for the transactions of one of Laravel\'s connections.');
        }
        if ($connection->transactionLevel() === 0) {
            $write();

            return;
        }
        $this->await($connection, $write, new \ArrayObject(['done' => false]), $droppedWhenRunAgain);
    }

    /**
     * Run a write when the transaction open now ends, or wait again for the one around it.
     *
     * @param  Connection  $connection  The connection.
     * @param  \Closure(): void  $write  The write.
     * @param  \ArrayObject<string, bool>  $state  Whether it ran, shared by both ends so it runs once.
     * @param  bool  $droppedWhenRunAgain  Whether it is dropped where the end is a try that will be run again.
     */
    private function await(Connection $connection, \Closure $write, \ArrayObject $state, bool $droppedWhenRunAgain): void
    {
        $ended = function (bool $committed) use ($connection, $write, $state, $droppedWhenRunAgain): void {
            if ($state['done']) {
                return;
            }
            if ($connection->transactionLevel() > 0) {
                $this->await($connection, $write, $state, $droppedWhenRunAgain);

                return;
            }
            $state['done'] = true;
            if ($committed) {
                $this->runCommitted($write);

                return;
            }
            if ($this->tries->isEndingToRunAgain()) {
                // The next try asks it again.
                if ($droppedWhenRunAgain) {
                    return;
                }
            } else {
                // A rollback the transaction step did not ask to run again (one inside the commit): the try is
                // not run again, whatever the write throws.
                $this->tries->markUnrepeatable();
            }
            $write();
        };
        $connection->afterCommit(static function () use ($ended): void {
            $ended(true);
        });
        $connection->afterRollBack(static function () use ($ended): void {
            $ended(false);
        });
    }
}
