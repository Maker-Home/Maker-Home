<?php

declare(strict_types=1);

namespace App\Jobs\Backups;

use App\Services\Backups\BackupWatch;

/**
 * Reports a stale backup (docs/design.md OPS-36), once. The backups part's service provider schedules it
 * every hour, beside the work it watches and never in place of it: it makes no backup. It is not a
 * queued job: the scheduler runs it in the tick.
 */
final readonly class WatchBackups
{
    /**
     * The job's key, its name on the schedule.
     */
    public static function key(): string
    {
        return 'backups.watch';
    }

    /**
     * Look.
     *
     * @param  BackupWatch  $watch  The watch.
     */
    public function handle(BackupWatch $watch): void
    {
        $watch->check();
    }
}
