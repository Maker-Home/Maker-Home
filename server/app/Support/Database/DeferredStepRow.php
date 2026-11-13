<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Enums\DeferredStepKind;
use App\Enums\DeferredStepState;

/**
 * One row of `migration_steps`: a deferred step of a migration, or its cleanup, and how it stands.
 */
final readonly class DeferredStepRow
{
    /**
     * @param  string  $migration  The migration's name.
     * @param  DeferredStepKind  $kind  A step or the cleanup.
     * @param  int  $position  The step's place in the migration's list, from 1; 0 for the cleanup.
     * @param  string  $description  What it does.
     * @param  DeferredStepState  $state  Where it stands.
     * @param  int  $attempts  How many times its work was started.
     * @param  ?string  $error  The last failure or refusal, when its state is failed.
     * @param  ?string  $startedAt  When its last attempt started, as the database wrote it.
     * @param  ?string  $endedAt  When its last attempt or refusal ended.
     */
    public function __construct(
        public string $migration,
        public DeferredStepKind $kind,
        public int $position,
        public string $description,
        public DeferredStepState $state,
        public int $attempts,
        public ?string $error,
        public ?string $startedAt,
        public ?string $endedAt,
    ) {}
}
