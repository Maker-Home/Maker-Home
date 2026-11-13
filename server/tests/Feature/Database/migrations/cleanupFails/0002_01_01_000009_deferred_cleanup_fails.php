<?php

/*
 * For the tests only: a migration whose two steps succeed and whose cleanup fails until the test opens a
 * gate, so a failing cleanup can be seen to be recorded, logged and run again, and to halt nothing.
 */

declare(strict_types=1);

use App\Contracts\HasDeferredSteps;
use App\Support\Database\DeferredStep;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration implements HasDeferredSteps
{
    /**
     * Make the gate and the table the steps write.
     */
    public function up(): void
    {
        DB::statement('CREATE TABLE deferred_cleanup_fails_gate (opened boolean PRIMARY KEY)');
        DB::statement('CREATE TABLE deferred_cleanup_fails (marker text PRIMARY KEY)');
    }

    /**
     * Two steps that always succeed.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::sql('Write step 1', "INSERT INTO deferred_cleanup_fails VALUES ('step 1') ON CONFLICT DO NOTHING"),
            DeferredStep::sql('Write step 2', "INSERT INTO deferred_cleanup_fails VALUES ('step 2') ON CONFLICT DO NOTHING"),
        ];
    }

    /**
     * Fail while the gate is shut; mark that it ran once it is open.
     *
     * @throws RuntimeException While the gate is shut.
     */
    #[Override]
    public function cleanup(): void
    {
        if (DB::table('deferred_cleanup_fails_gate')->where('opened', true)->doesntExist()) {
            throw new RuntimeException('The cleanup gate is shut.');
        }
        DB::insert("INSERT INTO deferred_cleanup_fails VALUES ('cleanup') ON CONFLICT DO NOTHING");
    }
};
