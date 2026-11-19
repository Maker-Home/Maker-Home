<?php

/*
 * The integration key that resumed a renewal (docs/design.md PAY-6, API-22): a key given the permission to
 * run billing resumes a renewal, and the resumption records the key as who resumed it.
 * `resumed_by_person_id` may now be null, and the table gains `resumed_by_integration_key_id`. A renewal
 * is always resumed by someone, so a check holds that exactly one of the two is set. Every row on file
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
     * Add the key's column beside the person's, and hold that exactly one of them is set.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE renewal_resumptions ALTER COLUMN resumed_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('renewal_resumptions', 'resumed_by_integration_key_id')) {
            Schema::table('renewal_resumptions', function (Blueprint $table): void {
                $table->foreignId('resumed_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('resumed_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE renewal_resumptions DROP CONSTRAINT IF EXISTS renewal_resumptions_one_resumed_by');
        DB::statement('ALTER TABLE renewal_resumptions ADD CONSTRAINT renewal_resumptions_one_resumed_by CHECK ((resumed_by_person_id IS NULL) <> (resumed_by_integration_key_id IS NULL))');
    }
};
