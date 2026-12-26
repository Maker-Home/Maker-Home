<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\Catalogue\Permission;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\ShownWith;

/**
 * Where the system stands, as the API gives it (ADM-17, OPS-4, OPS-11, OPS-12, INT-12):
 * the code's version, the database's migrations, the scheduler, the job queue and the plugins. It holds
 * no path, folder, host, connection string or secret.
 */
#[Example(['version' => '0f3a9c2b7d4e5f6071829a3b4c5d6e7f8a9b0c1d'])]
final readonly class SystemStatus
{
    /**
     * @param  ?string  $version  The commit the running code is on, forty hex digits; null where it cannot be read.
     * @param  DatabaseStatus  $database  Where the database's migrations and their deferred steps stand. Derived.
     * @param  SchedulerStatus  $scheduler  How the scheduler is doing. Derived.
     * @param  JobQueueStatus  $jobQueue  How the job queue is doing. Derived.
     * @param  ?PluginsStatus  $plugins  What waits on an admin among the plugins; left out without the permission to see plugins. Derived.
     */
    public function __construct(
        public ?string $version,
        #[Derived] public DatabaseStatus $database,
        #[Derived] public SchedulerStatus $scheduler,
        #[Derived] public JobQueueStatus $jobQueue,
        #[ShownWith(Permission::SystemPluginFaultView)] #[Derived] public ?PluginsStatus $plugins,
    ) {}
}
