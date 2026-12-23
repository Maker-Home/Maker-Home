<?php

/*
 * The queue connection of import runs, `imports`, becomes the connection of long jobs, `long`, with its
 * queue of the same name, which mh-long-worker drains (`docs/reference/architecture.md`, OPS-20, MIG-3). A job
 * left under the old name would wait for good, since no worker takes that queue any more, so every job
 * on the queue `imports` moves to `long`: a waiting one, and one a worker held when it was stopped, which
 * the long connection hands on after its time as the old one did. A failed job that names the old
 * connection or queue is given the new name, so its record says where it would go back to. In each
 * payload the job's own connection and queue, as PHP's serialized form writes them inside the JSON text,
 * are rewritten to the new name as well. The text is replaced and never read as JSON, since a payload may
 * hold an escaped NUL, which PostgreSQL's JSON types refuse. No other job and no other column changes.
 *
 * It runs, as every migration is, while the workers are stopped (mh update), so no worker takes a job
 * from either queue meanwhile. A worker on the new code started before it has run takes nothing under
 * the old name, and the job waits there until it runs. It names the old and the new name as plain
 * strings. Run again, it finds nothing under the old name and changes nothing.
 *
 * jobs and failed_jobs are working tables that Laravel writes itself, so the change is statements of
 * its own.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The connection's and its queue's old name. */
    private const string OLD = 'imports';

    /** Their new name. */
    private const string NEW = 'long';

    /**
     * Move each job under the old name to the new one, and give each failed job that names it the new.
     */
    public function up(): void
    {
        $payload = 'replace(replace(payload, ?, ?), ?, ?)';
        $names = [...self::serialized('connection'), ...self::serialized('queue')];
        DB::update("UPDATE jobs SET queue = ?, payload = {$payload} WHERE queue = ?", [self::NEW, ...$names, self::OLD]);
        DB::update(
            "UPDATE failed_jobs SET connection = CASE WHEN connection = ? THEN ? ELSE connection END, queue = CASE WHEN queue = ? THEN ? ELSE queue END, payload = {$payload} WHERE connection = ? OR queue = ?",
            [self::OLD, self::NEW, self::OLD, self::NEW, ...$names, self::OLD, self::OLD],
        );
    }

    /**
     * One property of a job under the old name and under the new, as PHP serializes the property inside
     * the payload's JSON text, where each quote is escaped.
     *
     * @param  string  $property  The property's name.
     * @return array{string, string} The old text, then the new.
     */
    private static function serialized(string $property): array
    {
        $text = static fn (string $value): string => str_replace('"', '\\"', serialize($property).serialize($value));

        return [$text(self::OLD), $text(self::NEW)];
    }
};
