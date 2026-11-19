<?php

/*
 * The integration key that declined an appeal of a no-show (docs/design.md EVT-21, API-22): a key given the
 * permission to decide blocks declines an appeal, and the appeal records the key as who declined it. The
 * table gains `declined_by_integration_key_id`, the key, null for one a person declined, or not declined. A
 * check holds that at most one of the two is set. `no_show_appeals_declined_whole` is made again: a
 * declined appeal names exactly one who declined it, with its reason, and one not declined names neither.
 * Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('no_show_appeals', 'declined_by_integration_key_id')) {
            Schema::table('no_show_appeals', function (Blueprint $table): void {
                $table->foreignId('declined_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('declined_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE no_show_appeals DROP CONSTRAINT IF EXISTS no_show_appeals_one_declined_by');
        DB::statement('ALTER TABLE no_show_appeals ADD CONSTRAINT no_show_appeals_one_declined_by CHECK (declined_by_person_id IS NULL OR declined_by_integration_key_id IS NULL)');
        DB::statement('ALTER TABLE no_show_appeals DROP CONSTRAINT IF EXISTS no_show_appeals_declined_whole');
        DB::statement('ALTER TABLE no_show_appeals ADD CONSTRAINT no_show_appeals_declined_whole CHECK ((declined_at IS NULL) = (declined_by_person_id IS NULL AND declined_by_integration_key_id IS NULL) AND (declined_at IS NULL) = (decline_reason IS NULL))');
    }
};
