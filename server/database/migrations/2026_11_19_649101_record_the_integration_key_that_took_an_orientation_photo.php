<?php

/*
 * The integration key that took an orientation photo (docs/design.md MEM-13, API-22): a key given the
 * permission to set orientation photos sets one, and the photo records the key. The table gains
 * `taken_by_integration_key_id` beside `taken_by_person_id`, which stays nullable since a photo may be
 * kept with nobody calling, so at most one of the two is set. A photo set again writes both. Every row on
 * file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('person_orientation_photos', 'taken_by_integration_key_id')) {
            Schema::table('person_orientation_photos', function (Blueprint $table): void {
                $table->foreignId('taken_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('taken_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE person_orientation_photos DROP CONSTRAINT IF EXISTS person_orientation_photos_one_taken_by');
        DB::statement('ALTER TABLE person_orientation_photos ADD CONSTRAINT person_orientation_photos_one_taken_by CHECK (taken_by_person_id IS NULL OR taken_by_integration_key_id IS NULL)');
    }
};
