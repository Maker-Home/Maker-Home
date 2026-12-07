<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Contracts\DatabaseHostDisk;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\System\DatabaseStatus;
use App\Http\Resources\System\JobQueueStatus;
use App\Http\Resources\System\PluginsStatus;
use App\Http\Resources\System\SchedulerStatus;
use App\Http\Resources\System\SystemStatus;
use App\Services\Database\DiskGuard;
use App\Services\Database\MigrationStatus;
use App\Services\Integrations\PluginsWaiting;
use App\Services\JobQueue\JobQueueItems;
use App\Services\Scheduling\SchedulerRuns;
use App\Services\System\Health;
use App\Support\Api\Caller;
use App\Support\Backups\CheckoutVersion;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Read where the system stands (docs/design.md ADM-17, OPS-4, OPS-11, OPS-12, INT-12): the admin's page of
 * the system's status calls it when it opens, and again while it is open. It answers the commit the code
 * is on; whether the database is up to date with the code, the migrations that wait, the newest upgrade,
 * which migrations' deferred steps are running, have failed or wait, and the free disk the steps need;
 * when the scheduler last started a run, whether it has stopped and how many runs failed in the last 24
 * hours; how many items of the job queue wait and have failed, and whether it is stuck; and, to a caller
 * who may see the plugins, how many plugins in use and settings wait on an admin. Whether the scheduler
 * has stopped and the job queue is stuck are decided as the health address decides them. It applies,
 * schedules and changes nothing, and answers no path, host, connection string or secret.
 */
final readonly class ReadSystemStatus
{
    /** How far back the failed runs are counted, in hours. */
    private const int FAILED_RUNS_HOURS = 24;

    /**
     * @param  MigrationStatus  $migrations  Where the migrations and their steps stand.
     * @param  DatabaseHostDisk  $disk  The database host's free disk, as the disk guard measures it.
     * @param  DiskGuard  $guard  The margin it keeps.
     * @param  Health  $health  What the health address watches.
     * @param  SchedulerRuns  $runs  The scheduler's runs.
     * @param  JobQueueItems  $queue  The job queue's items.
     * @param  PluginsWaiting  $plugins  What waits on an admin among the plugins.
     * @param  CheckoutVersion  $version  The commit the code is on.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the plugins.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private MigrationStatus $migrations,
        private DatabaseHostDisk $disk,
        private DiskGuard $guard,
        private Health $health,
        private SchedulerRuns $runs,
        private JobQueueItems $queue,
        private PluginsWaiting $plugins,
        private CheckoutVersion $version,
        private PermissionAnswer $permissions,
        private ClockInterface $clock,
    ) {}

    /**
     * The status now.
     *
     * @param  Request  $request  The call, which carries the caller.
     */
    public function __invoke(Request $request): SystemStatus
    {
        $now = CarbonImmutable::instance($this->clock->now());
        $applied = $this->migrations->applied();
        $watch = $this->health->watch($now);
        $plugins = null;
        if ($this->permissions->holdsForEveryRecord(Caller::of($request), Permission::SystemPluginFaultView) === true) {
            $plugins = new PluginsStatus(count($this->plugins->plugins()), count($this->plugins->settings()));
        }

        return new SystemStatus(
            $this->version->commit(),
            DatabaseStatus::of(
                $applied,
                $this->migrations->waiting($applied),
                $this->migrations->steps($this->migrations->listedWithSteps($applied)),
                $this->disk->measure()->freeBytes,
                $this->guard->marginBytes(),
            ),
            new SchedulerStatus($watch->lastRunStartedAt, $watch->schedulerStopped, $this->runs->failedSince($now->subHours(self::FAILED_RUNS_HOURS))),
            new JobQueueStatus($watch->untakenCount, $this->queue->failedCount(), $watch->oldestWaitingSince, $watch->queueStuck),
            $plugins,
        );
    }
}
