<?php

declare(strict_types=1);

namespace App\Services\Audit;

use Closure;

/**
 * Whether a migration's work is running in this process, which is when the write guard lets every
 * statement through (docs/codingStandards.md, Database and data: a raw statement is written only in a
 * migration or a working store).
 *
 * Laravel's migrator opens it as a run of migrations starts and closes it when the run ends (the audit
 * service provider listens for both, and closes it too when any command finishes, so a run that failed
 * part way leaves nothing open). It stays open across Laravel's own `MigrationEnded`, so what listens for
 * that inside the migration's transaction is still the migration's work. A deferred step or cleanup runs
 * later, outside the migrator, and is run inside {@see during()}. One window serves every connection of
 * the process.
 */
final class MigrationWindow
{
    /** Whether the migrator is running migrations. */
    private bool $migrating = false;

    /** How deep the work run through {@see during()} is. */
    private int $depth = 0;

    /**
     * The migrator has started running migrations.
     */
    public function open(): void
    {
        $this->migrating = true;
    }

    /**
     * The migrator has finished, or the command that ran it has.
     */
    public function close(): void
    {
        $this->migrating = false;
    }

    /**
     * Whether a migration's work is running.
     */
    public function isOpen(): bool
    {
        return $this->migrating || $this->depth > 0;
    }

    /**
     * Run a migration's own work outside the migrator, such as a deferred step or a cleanup, with the
     * window open for that work alone.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work  The step.
     * @return TResult What it returned.
     */
    public function during(Closure $work): mixed
    {
        $this->depth++;
        try {
            return $work();
        } finally {
            $this->depth--;
        }
    }
}
