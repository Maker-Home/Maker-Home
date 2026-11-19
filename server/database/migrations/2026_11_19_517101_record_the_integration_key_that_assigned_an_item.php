<?php

/*
 * The integration key that assigned an item to a person (docs/design.md SVC-2, API-22): a key given the
 * permission to assign items assigns one as an admin does, and the holding records the key as who assigned
 * it. The table gains `assigned_by_integration_key_id`, null for a holding a person assigned, one a member
 * took, or one an import brought. A check holds that at most one of the two is set. Every row on file
 * keeps its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that they fit together.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('recurring_items', 'assigned_by_integration_key_id')) {
            Schema::table('recurring_items', function (Blueprint $table): void {
                $table->foreignId('assigned_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('assigned_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE recurring_items DROP CONSTRAINT IF EXISTS recurring_items_one_assigned_by');
        DB::statement('ALTER TABLE recurring_items ADD CONSTRAINT recurring_items_one_assigned_by CHECK (assigned_by_person_id IS NULL OR assigned_by_integration_key_id IS NULL)');
    }
};
