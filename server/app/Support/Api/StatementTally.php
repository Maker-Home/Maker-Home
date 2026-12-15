<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Middleware\AddServerTiming;

/**
 * A running count of the database statements the process has run and the time they took, on every
 * connection, as Laravel's `QueryExecuted` event reports each one. It only grows: {@see AddServerTiming}
 * reads it as a request starts and as it ends, and the difference is that request's share. Nothing of a
 * statement is kept but its time.
 */
final class StatementTally
{
    /** How many statements have run. */
    private int $statements = 0;

    /** How long they took together, in milliseconds. */
    private float $milliseconds = 0.0;

    /**
     * Count one statement.
     *
     * @param  float  $milliseconds  How long it took, as the session reports it.
     */
    public function add(float $milliseconds): void
    {
        $this->statements++;
        $this->milliseconds += $milliseconds;
    }

    /**
     * How many statements have run so far.
     */
    public function statements(): int
    {
        return $this->statements;
    }

    /**
     * How long the statements run so far took together, in milliseconds.
     */
    public function milliseconds(): float
    {
        return $this->milliseconds;
    }
}
