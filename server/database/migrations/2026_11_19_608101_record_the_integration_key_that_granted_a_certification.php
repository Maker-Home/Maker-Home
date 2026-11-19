<?php

/*
 * The integration key that granted a certification (docs/design.md CERT-3, API-22): a key given the
 * permission grants one, by hand or by the act that grants it, adding an instructor, accepting an
 * application or giving effect to a class's attendance, and the grant records the key as who granted it.
 * The table gains `granted_by_integration_key_id`, the key, null for a grant a person made or one by nobody
 * on record, as an import's. A check holds that at most one of the two is set. Every row on file keeps its
 * person and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('certification_grants', 'granted_by_integration_key_id')) {
            Schema::table('certification_grants', function (Blueprint $table): void {
                $table->foreignId('granted_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('granted_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE certification_grants DROP CONSTRAINT IF EXISTS certification_grants_one_granted_by');
        DB::statement('ALTER TABLE certification_grants ADD CONSTRAINT certification_grants_one_granted_by CHECK (granted_by_person_id IS NULL OR granted_by_integration_key_id IS NULL)');
    }
};
