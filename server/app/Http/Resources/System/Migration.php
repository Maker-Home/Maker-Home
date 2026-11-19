<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\MigrationState;
use App\Enums\MigrationStepsState;
use App\Support\Database\MigrationEntry;
use App\Support\Database\MigrationStepStatus;

/**
 * A database migration, as the API gives it (docs/design.md ADM-17, OPS-11): applied or waiting, the
 * upgrade that applied it and when, whether the code holds its file, and its deferred steps.
 */
final readonly class Migration
{
    /**
     * @param  string  $name  The migration's name, its file name without the extension.
     * @param  MigrationState  $state  Whether it has applied or waits.
     * @param  ?int  $upgrade  The number of the upgrade that applied it; null while it waits.
     * @param  bool  $inCode  Whether the code holds its file; false for one applied by code that no longer holds it.
     * @param  ?\DateTimeInterface  $appliedAt  When it applied; null while it waits, and for one applied before the moment was recorded.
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
