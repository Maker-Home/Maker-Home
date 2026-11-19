<?php

/*
 * The integration key that made a version of a document (docs/design.md CNT-4, API-22): a key given the
 * permission to write documents makes, publishes, puts a file on and removes a file from a document, and the
 * version records the key. The table gains `made_by_integration_key_id`. A version made by the system, as a
 * key's did before, names neither, so at most one of its makers is set. Every row on file keeps its person
 * and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('document_versions', 'made_by_integration_key_id')) {
            Schema::table('document_versions', function (Blueprint $table): void {
                $table->foreignId('made_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('made_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE document_versions DROP CONSTRAINT IF EXISTS document_versions_one_made_by');
        DB::statement('ALTER TABLE document_versions ADD CONSTRAINT document_versions_one_made_by CHECK (made_by_person_id IS NULL OR made_by_integration_key_id IS NULL)');
    }
};
