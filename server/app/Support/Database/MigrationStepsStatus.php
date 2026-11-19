<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Enums\MigrationStepsState;

/**
 * How one migration's deferred steps and its cleanup stand, as shown.
 */
final readonly class MigrationStepsStatus
{
    /**
     * @param  list<MigrationStepStatus>  $steps  Its steps in order, then its cleanup.
     * @param  MigrationStepsState  $state  How they stand as a whole.
     * @param  bool  $lockHeld  Whether a process held the migration's lock when it was asked; false where it
     *                          was not asked, since every step had succeeded.
     */
    public function __construct(
        public array $steps,
        public MigrationStepsState $state,
        public bool $lockHeld,
    ) {}
}
