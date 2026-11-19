<?php

/*
 * For the tests only: a migration with one step, so a run refused because the disk probe failed can be
 * seen to store an error that holds no path and no statement.
 */

declare(strict_types=1);

use App\Contracts\HasDeferredSteps;
use App\Support\Database\DeferredStep;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration implements HasDeferredSteps
{
    /**
     * Nothing changes at once.
     */
    public function up(): void {}

    /**
     * One step that changes nothing.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Nothing at all', 'SELECT 1'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
