<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\MigrationStepsState;
use App\Support\Contract\Example;
use App\Support\Database\MigrationStepsStatus;

/**
 * Where the database's migrations stand, as the API gives it (ADM-17, OPS-11).
 */
#[Example(['upToDate' => true, 'appliedCount' => 412, 'waitingCount' => 0, 'waiting' => [], 'lastUpgrade' => 38, 'stepsRunning' => [], 'stepsFailed' => [], 'stepsWaiting' => [], 'freeDiskBytes' => 52613349376, 'diskMarginBytes' => 2147483648])]
final readonly class DatabaseStatus
{
    /**
     * @param  bool  $upToDate  Whether every migration the code holds has applied.
     * @param  int  $appliedCount  The migrations applied.
     * @param  int  $waitingCount  The migrations the code holds that have not applied.
     * @param  list<string>  $waiting  Their names, in the order they would apply.
     * @param  ?int  $lastUpgrade  The newest upgrade's number, as the record of migrations numbers its batches; null where none has run.
     * @param  list<string>  $stepsRunning  The migrations whose deferred steps a process is running now.
     * @param  list<string>  $stepsFailed  The migrations with a deferred step that failed or was interrupted.
     * @param  list<string>  $stepsWaiting  The migrations with a deferred step waiting and no process running them.
     * @param  ?int  $freeDiskBytes  The database host's free disk as the disk guard measures it; null where unreadable, and deferred steps then do not run.
     * @param  int  $diskMarginBytes  The free disk the guard keeps.
     */
    public function __construct(
        public bool $upToDate,
        public int $appliedCount,
        public int $waitingCount,
        public array $waiting,
        public ?int $lastUpgrade,
        public array $stepsRunning,
        public array $stepsFailed,
        public array $stepsWaiting,
        public ?int $freeDiskBytes,
        public int $diskMarginBytes,
    ) {}

    /**
     * The answer for the migrations as they stand.
     *
     * @param  array<string, int>  $applied  The upgrade's number of each migration applied, by name.
     * @param  list<string>  $waiting  The migrations that wait, in the order they would apply.
     * @param  array<string, MigrationStepsStatus>  $steps  How each migration's steps stand, by name, in name order.
     * @param  ?int  $freeDiskBytes  The free disk; null where it cannot be read.
     * @param  int  $diskMarginBytes  The margin the guard keeps.
     */
    public static function of(array $applied, array $waiting, array $steps, ?int $freeDiskBytes, int $diskMarginBytes): self
    {
        $named = static fn (MigrationStepsState $state): array => array_keys(array_filter($steps, static fn (MigrationStepsStatus $status): bool => $status->state === $state));

        return new self(
            $waiting === [],
            count($applied),
            count($waiting),
            $waiting,
            $applied === [] ? null : max($applied),
            $named(MigrationStepsState::Running),
            $named(MigrationStepsState::Failed),
            $named(MigrationStepsState::Waiting),
            $freeDiskBytes,
            $diskMarginBytes,
        );
    }
}
