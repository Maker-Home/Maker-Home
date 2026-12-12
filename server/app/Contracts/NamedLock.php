<?php

declare(strict_types=1);

namespace App\Contracts;

use Illuminate\Database\ConnectionInterface;

/**
 * Named locks: the one way code takes a lock by name (docs/codingStandards.md, Database and data).
 *
 * A name becomes a PostgreSQL advisory lock. Advisory locks belong to one database, so a name is exactly
 * as wide as the data it guards: two test runs on one server never meet. Two forms:
 *
 * - The transaction form, preferred: taken inside an open transaction and released by the database when
 *   that transaction commits or rolls back, so it can never be left behind.
 * - The session form, for long work that runs outside a transaction (deferred migration steps): held by
 *   the connection until it is released or the connection closes, which happens when the process dies.
 *   It is counted: taken twice, it is released twice.
 *
 * A wait is in seconds, fractions honored; 0 does not wait. A lock not taken is an answer, not an error:
 * another holder still has it.
 */
interface NamedLock
{
    /**
     * Take a lock until the current transaction ends.
     *
     * @param  string  $name  The lock's name, unique within the database, such as `audit.chain`.
     * @param  float  $waitSeconds  How long to wait for a holder to let go.
     * @param  ?ConnectionInterface  $connection  The connection whose transaction holds it; the default
     *                                            connection when null.
     * @return bool Whether it was taken.
     *
     * @throws \LogicException When no transaction is open, since the lock would end at once.
     */
    public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool;

    /**
     * Take a lock for this connection, until it is released or the connection closes.
     *
     * @param  string  $name  The lock's name.
     * @param  float  $waitSeconds  How long to wait for a holder to let go.
     * @return bool Whether it was taken.
     */
    public function acquireForSession(string $name, float $waitSeconds): bool;

    /**
     * Release one hold of a session lock this connection took.
     *
     * @param  string  $name  The lock's name.
     * @return bool Whether this connection held it.
     */
    public function releaseForSession(string $name): bool;

    /**
     * Whether any connection holds the lock now. A read, for reporting that guarded work is in flight;
     * never for deciding whether to do it, which is what taking the lock is for.
     *
     * @param  string  $name  The lock's name.
     */
    public function isHeld(string $name): bool;
}
