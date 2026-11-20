<?php

/*
 * The integration key that made a blast, and the one that ordered its send (docs/design.md MSG-4, API-22):
 * a key given the permission makes a blast and orders its send as an admin does, and the blast records the
 * key. `blasts` gains `made_by_integration_key_id` beside `made_by_person_id`, and
 * `ordered_by_integration_key_id` beside `ordered_by_person_id`, each with its index. Each person column may
 * already be null: a draft has no orderer, a canceled send clears who ordered it, and a blast a key made
 * before this names no maker. At most one of each pair is set. Every row on file keeps its people and names
 * no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add each key's column beside its person's, and hold that at most one of each pair is set.
     */
    public function up(): void
    {
        foreach (['made', 'ordered'] as $verb) {
            if (! Schema::hasColumn('blasts', "{$verb}_by_integration_key_id")) {
                Schema::table('blasts', function (Blueprint $table) use ($verb): void {
                    $table->foreignId("{$verb}_by_integration_key_id")->nullable()->constrained('integration_keys');
                    $table->index("{$verb}_by_integration_key_id");
                });
            }
            DB::statement("ALTER TABLE blasts DROP CONSTRAINT IF EXISTS blasts_one_{$verb}_by");
            DB::statement("ALTER TABLE blasts ADD CONSTRAINT blasts_one_{$verb}_by CHECK ({$verb}_by_person_id IS NULL OR {$verb}_by_integration_key_id IS NULL)");
        }
    }
};
