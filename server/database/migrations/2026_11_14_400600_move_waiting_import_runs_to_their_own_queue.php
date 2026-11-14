<?php

/*
 * An import run waiting on the default queue moves to the queue of import runs (docs/design.md R86,
 * MIG-3). A run pushed before import runs had a connection of their own waits on `default`, where
 * mh-worker would take it and run it for up to an hour on a connection that hands a claimed job to
 * another worker after minutes: the second would find its one try spent and fail it while the first
 * still worked. Moved to `imports`, it is taken by mh-import-worker, whose connection hands a job on only
 * after the longest run may end. Both connections are one table, so the queue column is all that moves.
 * A run a worker holds is left as it is, and so is every other job. Run, as every migration is, while
 * the workers are stopped (mh update). A failed run that is tried again goes to its own connection by
 * App\Services\JobQueue\JobQueueItems::retry().
 *
 * jobs is a working table that Laravel writes itself, so the change is a statement of its own.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The queue of import runs, as the job's class names it now. */
    private const string QUEUE = 'imports';

    /**
     * An import run's name as its payload's JSON text writes it, with each backslash escaped. The text is
     * searched and never read as JSON: a payload may hold an escaped NUL, which PostgreSQL's JSON types
     * refuse.
     */
    private const string JOB = '"displayName":"App\\\\Jobs\\\\Imports\\\\RunImport"';

    /**
     * Move each waiting run to the queue of import runs.
     */
    public function up(): void
    {
        DB::update(
            'UPDATE jobs SET queue = ? WHERE queue <> ? AND reserved_at IS NULL AND position(? IN payload) > 0',
            [self::QUEUE, self::QUEUE, self::JOB],
        );
    }
};
