<?php

/*
 * The integration key that ordered a charge for a payer (docs/design.md PAY-6, PAY-33, API-22): a key
 * given the permission to charge a saved method bills an account now, or charges for a change of plan, and
 * the charge records the key as who ordered it. The table gains `ordered_by_integration_key_id`, null for
 * a charge a person ordered, its payer's own, or the system's. A check holds that at most one of the two
 * is set. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to run
 * again.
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
        if (! Schema::hasColumn('charges', 'ordered_by_integration_key_id')) {
            Schema::table('charges', function (Blueprint $table): void {
                $table->foreignId('ordered_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('ordered_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE charges DROP CONSTRAINT IF EXISTS charges_one_ordered_by');
        DB::statement('ALTER TABLE charges ADD CONSTRAINT charges_one_ordered_by CHECK (ordered_by_person_id IS NULL OR ordered_by_integration_key_id IS NULL)');
    }
};
