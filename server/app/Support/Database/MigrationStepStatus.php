<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Enums\MigrationStepState;

/**
 * One deferred step of a migration, or its cleanup, as recorded, with the state it is shown in.
 */
final readonly class MigrationStepStatus
{
    /**
     * @param  DeferredStepRow  $row  The step as `migration_steps` records it.
     * @param  MigrationStepState  $state  Its state as shown: interrupted where it is recorded as running
     *                                     and no process holds its migration's lock.
     */
    public function __construct(
        public DeferredStepRow $row,
        public MigrationStepState $state,
    ) {}
}
