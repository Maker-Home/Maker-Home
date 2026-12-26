<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\DeferredStepType;
use App\Enums\MigrationStepState;
use App\Support\Contract\Example;
use App\Support\Database\MigrationStepStatus;
use Carbon\CarbonImmutable;

/**
 * One deferred step of a migration, or its cleanup, as the API gives it (ADM-17, OPS-11).
 * Its error is answered as the record of steps holds it, which keeps no value a statement bound.
 */
#[Example(['type' => 'step', 'position' => 1, 'description' => 'Copies each unit\'s location to its new column.', 'state' => 'succeeded', 'attempts' => 1, 'startedAt' => '2030-05-01T06:00:05Z', 'endedAt' => '2030-05-01T06:00:09Z', 'error' => null])]
final readonly class MigrationStep
{
    /**
     * @param  DeferredStepType  $type  A step or the cleanup.
     * @param  ?int  $position  Its place from 1; null for the cleanup.
     * @param  string  $description  What it does.
     * @param  MigrationStepState  $state  Where it stands.
     * @param  int  $attempts  How many times its work was started.
     * @param  ?\DateTimeInterface  $startedAt  When its last attempt started; null where it never has.
     * @param  ?\DateTimeInterface  $endedAt  When its last attempt or refusal ended; null where none has.
     * @param  ?string  $error  Its last failure or refusal, as recorded.
     */
    public function __construct(
        public DeferredStepType $type,
        public ?int $position,
        public string $description,
        public MigrationStepState $state,
        public int $attempts,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $endedAt,
        public ?string $error,
    ) {}

    /**
     * The answer for one step.
     *
     * @param  MigrationStepStatus  $step  The step as recorded, with its state as shown.
     */
    public static function of(MigrationStepStatus $step): self
    {
        $row = $step->row;

        return new self(
            $row->type,
            $row->type === DeferredStepType::Cleanup ? null : $row->position,
            $row->description,
            $step->state,
            $row->attempts,
            $row->startedAt === null ? null : CarbonImmutable::parse($row->startedAt),
            $row->endedAt === null ? null : CarbonImmutable::parse($row->endedAt),
            $row->error,
        );
    }
}
