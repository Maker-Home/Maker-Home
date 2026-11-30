<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Http\Middleware\WrapInTransaction;
use App\Services\Database\CommitBeforeCallOut;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\RollbackProofWrites;
use App\Services\RateLimits\AfterTransactions;

/**
 * The try of an API write that is open now (docs/design.md API-28): a write the database ends for a
 * deadlock or a serialization failure is run again whole by the transaction step, up to {@see TRIES}
 * tries in all ({@see WrapInTransaction}).
 *
 * A try that did something a rollback does not undo is marked, and is never run again: a call to a plugin,
 * which reaches an outside system ({@see PluginGuard}), and a write kept through a rollback
 * ({@see RollbackProofWrites}). While the step rolls back a try it will run again, a count that waits for
 * the transaction to end is dropped, since the next try asks it again ({@see AfterTransactions}).
 *
 * One per request, held in memory, and nothing is open outside the step.
 */
final class TransactionTry
{
    /** The most tries a write is given. */
    public const int TRIES = 3;

    /** The open try's number, from 1; 0 while none is open. */
    private int $number = 0;

    /** Whether the open try did something that must not be done twice. */
    private bool $unrepeatable = false;

    /** Whether work run once the call's transaction committed failed: the write stands. */
    private bool $failedAfterCommit = false;

    /** Whether the operation committed the try's transaction itself, before a call out ({@see CommitBeforeCallOut}). */
    private bool $committed = false;

    /** Whether the step is rolling back a try it will run again. */
    private bool $endingToRunAgain = false;

    /**
     * Open a try, unmarked.
     *
     * @param  int  $number  Its number, from 1.
     */
    public function begin(int $number): void
    {
        $this->number = $number;
        $this->unrepeatable = false;
        $this->failedAfterCommit = false;
        $this->committed = false;
    }

    /**
     * Note that the operation is committing the try's transaction itself, before a call out that must find
     * what it wrote saved. The try is never run again after, and the step neither commits nor rolls it back.
     */
    public function markCommitted(): void
    {
        $this->unrepeatable = true;
        $this->committed = true;
    }

    /**
     * Whether the operation committed the try's transaction itself.
     */
    public function committed(): bool
    {
        return $this->committed;
    }

    /**
     * Forget all of a call, as a call's transaction step begins and once the call has been answered.
     */
    public function reset(): void
    {
        $this->begin(0);
    }

    /**
     * Close the open try; none is open after. Whether work after its commit failed is kept until the call has been
     * answered.
     */
    public function end(): void
    {
        $this->number = 0;
        $this->unrepeatable = false;
    }

    /**
     * The open try's number; 0 while none is open.
     */
    public function number(): int
    {
        return $this->number;
    }

    /**
     * Mark the open try as one that did something a rollback does not undo, so it is not run again.
     */
    public function markUnrepeatable(): void
    {
        $this->unrepeatable = true;
    }

    /**
     * Note that work run once the database committed the call's transaction failed. It is kept past the try's
     * end, for the answer: a write that stands is never answered as one to send again.
     */
    public function markFailedAfterCommit(): void
    {
        $this->failedAfterCommit = true;
    }

    /**
     * Whether work run once the database committed the call's transaction failed, so the write stands.
     */
    public function failedAfterCommit(): bool
    {
        return $this->failedAfterCommit;
    }

    /**
     * Whether the open try will be run again after it ended with this failure: it is a deadlock or a
     * serialization failure, the try is not marked, and it is not the last. A try is run again only while its
     * transaction is known to have been rolled back whole: work that runs once the database has committed marks
     * it first ({@see AfterTransactions}), so a write that committed is never run a second time.
     *
     * @param  \Throwable  $failure  What it ended with.
     */
    public function runsAgainAfter(\Throwable $failure): bool
    {
        return $this->number > 0 && $this->number < self::TRIES && ! $this->unrepeatable && ConcurrencyFailure::sqlStateOf($failure) !== null;
    }

    /**
     * Roll back a try that will be run again, with that known to what runs at the rollback.
     *
     * @param  \Closure(): void  $rollBack  The rollback.
     */
    public function endToRunAgain(\Closure $rollBack): void
    {
        $this->endingToRunAgain = true;
        try {
            $rollBack();
        } finally {
            $this->endingToRunAgain = false;
        }
    }

    /**
     * Whether the transaction ending now is a try that will be run again.
     */
    public function isEndingToRunAgain(): bool
    {
        return $this->endingToRunAgain;
    }
}
