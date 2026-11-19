<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Enums\MigrationState;

/**
 * One database migration as it stands: applied or waiting, the upgrade that applied it and when, whether the code
 * holds its file, and its deferred steps where it has them and they were read.
 */
final readonly class MigrationEntry
{
    /**
     * @param  string  $name  The migration's name, its file name without the extension.
     * @param  MigrationState  $state  Applied or waiting.
     * @param  ?int  $upgrade  The number of the upgrade that applied it, as Laravel's record numbers its batches; null while it waits.
     * @param  bool  $inCode  Whether the code holds its file.
     * @param  ?\DateTimeImmutable  $appliedAt  When it applied; null while it waits, and for one applied before the record kept the moment.
     * @param  ?MigrationStepsStatus  $steps  Its deferred steps; null where it has none, or they were not read.
     */
    public function __construct(
        public string $name,
        public MigrationState $state,
        public ?int $upgrade,
        public bool $inCode,
        public ?\DateTimeImmutable $appliedAt = null,
        public ?MigrationStepsStatus $steps = null,
    ) {}

    /**
     * The same migration with its deferred steps.
     *
     * @param  ?MigrationStepsStatus  $steps  Its steps; null where it has none.
     */
    public function withSteps(?MigrationStepsStatus $steps): self
    {
        return new self($this->name, $this->state, $this->upgrade, $this->inCode, $this->appliedAt, $steps);
    }
}
