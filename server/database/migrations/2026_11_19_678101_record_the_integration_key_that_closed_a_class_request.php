<?php

/*
 * The integration key that closed a class request (docs/design.md EVT-17, API-22): a key given the
 * permission closes any request as an admin does, and the request records the key. `class_requests` gains
 * `ended_by_integration_key_id`, beside `ended_by_person_id`, which may already be null: the system ends a
 * request when a class of its course is published, and a merge ends the later of two, and each sets neither
 * column. At most one of the two is set. Every row on file keeps its person and names no key. No foreign
 * key acts (R51). Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the key's column beside the person's, and hold that at most one is set.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('class_requests', 'ended_by_integration_key_id')) {
            Schema::table('class_requests', function (Blueprint $table): void {
                $table->foreignId('ended_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ended_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE class_requests DROP CONSTRAINT IF EXISTS class_requests_one_ended_by');
        DB::statement('ALTER TABLE class_requests ADD CONSTRAINT class_requests_one_ended_by CHECK (ended_by_person_id IS NULL OR ended_by_integration_key_id IS NULL)');
    }
};
