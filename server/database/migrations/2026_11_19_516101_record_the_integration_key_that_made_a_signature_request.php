<?php

/*
 * The integration key that made a signature request (docs/design.md AGR-6, API-22): a key given the
 * permission to record paper forms makes a request for a person to sign, and the request records the key
 * as who made it. `made_by_person_id` may now be null, and the table gains `made_by_integration_key_id`. A
 * request is always made by someone, so a check holds that exactly one of the two is set. Every row on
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
        DB::statement('ALTER TABLE signature_requests ALTER COLUMN made_by_person_id DROP NOT NULL');
        if (! Schema::hasColumn('signature_requests', 'made_by_integration_key_id')) {
            Schema::table('signature_requests', function (Blueprint $table): void {
                $table->foreignId('made_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('made_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE signature_requests DROP CONSTRAINT IF EXISTS signature_requests_one_made_by');
        DB::statement('ALTER TABLE signature_requests ADD CONSTRAINT signature_requests_one_made_by CHECK ((made_by_person_id IS NULL) <> (made_by_integration_key_id IS NULL))');
    }
};
