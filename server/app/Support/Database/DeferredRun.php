<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Enums\DeferredRunOutcome;

/**
 * How one run of a migration's deferred steps went: the outcome, and a line for each thing that
 * happened, for the person who asked and for the scheduler's run row.
 */
final readonly class DeferredRun
{
    /**
     * @param  string  $migration  The migration's name.
     * @param  DeferredRunOutcome  $outcome  How it ended.
     * @param  list<string>  $lines  What happened, in order.
     */
    public function __construct(
        public string $migration,
        public DeferredRunOutcome $outcome,
        public array $lines,
    ) {}
}
