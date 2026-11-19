<?php

/*
 * The integration key that closed a case of a failed payment (docs/design.md PAY-22, API-22): a key given
 * the permission to work recovery cases closes them, and the closing records the key as who closed it.
 * `closed_by_person_id` may now be null, and the table gains `closed_by_integration_key_id`. A case is
 * always closed by someone, so a check holds that exactly one of the two is set. Every row on file keeps
 * its person and names no key. No foreign key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that exactly one of them is set.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE recovery_closures ALTER COLUMN closed_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('recovery_closures', 'closed_by_integration_key_id')) {
            Schema::table('recovery_closures', function (Blueprint $table): void {
                $table->foreignId('closed_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('closed_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE recovery_closures DROP CONSTRAINT IF EXISTS recovery_closures_one_closed_by');
        DB::statement('ALTER TABLE recovery_closures ADD CONSTRAINT recovery_closures_one_closed_by CHECK ((closed_by_person_id IS NULL) <> (closed_by_integration_key_id IS NULL))');
    }
};
