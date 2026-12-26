<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\MigrationState;
use App\Enums\MigrationStepsState;
use App\Support\Contract\Example;
use App\Support\Database\MigrationEntry;
use App\Support\Database\MigrationStepStatus;

/**
 * A database migration, as the API gives it (ADM-17, OPS-11): applied or waiting, the
 * upgrade that applied it and when, whether the code holds its file, and its deferred steps.
 */
#[Example(['name' => '2030_05_01_100001_add_unit_locations', 'state' => 'applied', 'upgrade' => 38, 'inCode' => true, 'appliedAt' => '2030-05-01T06:00:00Z', 'stepsState' => 'succeeded'])]
final readonly class Migration
{
    /**
     * @param  string  $name  The migration's name, its file name without the extension.
     * @param  MigrationState  $state  Whether it has applied or waits.
     * @param  ?int  $upgrade  The number of the upgrade that applied it; null while it waits.
     * @param  bool  $inCode  Whether the code holds its file; false for one that applied and whose file is gone from the code.
     * @param  ?\DateTimeInterface  $appliedAt  When it applied; null while it waits, and for one whose moment was not recorded.
     * @param  ?MigrationStepsState  $stepsState  How its deferred steps stand as a whole: failed where one failed or was interrupted, else running where a process runs them, else waiting where one waits, else succeeded; null where it has none.
     * @param  list<MigrationStep>  $steps  Its deferred steps in order, then its cleanup; empty where it has none.
     */
    public function __construct(
        public string $name,
        public MigrationState $state,
        public ?int $upgrade,
        public bool $inCode,
        public ?\DateTimeInterface $appliedAt,
        public ?MigrationStepsState $stepsState,
        public array $steps,
    ) {}

    /**
     * The answer for one migration.
     *
     * @param  MigrationEntry  $entry  The migration, with its steps read.
     */
    public static function of(MigrationEntry $entry): self
    {
        return new self(
            $entry->name,
            $entry->state,
            $entry->upgrade,
            $entry->inCode,
            $entry->appliedAt,
            $entry->steps?->state,
            array_map(static fn (MigrationStepStatus $step): MigrationStep => MigrationStep::of($step), $entry->steps === null ? [] : $entry->steps->steps),
        );
    }
}
