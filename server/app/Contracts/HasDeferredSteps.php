<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Database\DeferredStep;

/**
 * A database migration with slow work (docs/design.md OPS-11, D162).
 *
 * `up()` runs during the upgrade, in the migration's one transaction. The deferred steps run afterwards,
 * in the background, in the order listed, each outside any transaction. Each step is safe to run again,
 * writes a large table in chunks of a few seconds each, and states the free disk it needs. `cleanup()`
 * runs only once every step of the migration has succeeded; it is the destructive last part that
 * depends on the steps being complete, such as dropping an old column, and it is safe to run again too.
 *
 * The steps are read from the migration file each time they run, so a migration lists the same steps
 * in the same order every time it is asked: a migration that has been applied is never amended.
 */
interface HasDeferredSteps
{
    /**
     * The migration's deferred steps, in the order they run.
     *
     * @return list<DeferredStep>
     */
    public function deferredSteps(): array;

    /**
     * The last part, run once every deferred step has succeeded, outside any transaction. An error is
     * recorded and logged and halts nothing; it is run again with the steps.
     */
    public function cleanup(): void;
}
