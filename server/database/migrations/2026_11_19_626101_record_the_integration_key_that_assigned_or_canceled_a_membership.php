<?php

/*
 * The integration key that assigned or canceled a membership (docs/design.md MEM-6, MEM-11, API-22): a key
 * given the permission assigns a sponsored membership and cancels one, and the membership records the key
 * as who did it. The table gains `assigned_by_integration_key_id` and `canceled_by_integration_key_id`, each
 * null where a person or the system acted. A check holds that at most one of each pair is set; neither
 * means the system. `memberships_assignment_whole` is made again: a sponsored membership, which carries
 * its reason, names exactly one who assigned it, a person or a key, and a paid one names neither. Every row
 * on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's columns beside the person's, and hold that they fit together.
     */
    public function up(): void
    {
        foreach (['assigned', 'canceled'] as $verb) {
            if (! Schema::hasColumn('memberships', "{$verb}_by_integration_key_id")) {
                Schema::table('memberships', function (Blueprint $table) use ($verb): void {
                    $table->foreignId("{$verb}_by_integration_key_id")->nullable()->constrained('integration_keys');
                    $table->index("{$verb}_by_integration_key_id");
                });
            }
            DB::statement("ALTER TABLE memberships DROP CONSTRAINT IF EXISTS memberships_one_{$verb}_by");
            DB::statement("ALTER TABLE memberships ADD CONSTRAINT memberships_one_{$verb}_by CHECK ({$verb}_by_person_id IS NULL OR {$verb}_by_integration_key_id IS NULL)");
        }
        DB::statement('ALTER TABLE memberships DROP CONSTRAINT IF EXISTS memberships_assignment_whole');
        DB::statement('ALTER TABLE memberships ADD CONSTRAINT memberships_assignment_whole CHECK ((assignment_reason IS NULL) = (assigned_by_person_id IS NULL AND assigned_by_integration_key_id IS NULL))');
    }
};
