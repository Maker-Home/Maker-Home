<?php

/*
 * The integration key that made an adjustment of an invoice line (docs/design.md PAY-5, API-22): a key's
 * cancel of a registration voids what was still owed for it as the key. The table gains
 * `made_by_integration_key_id`, null for an adjustment a person made or the system's own. A check holds
 * that at most one of the two is set; neither means the system. Every row on file keeps its person and
 * names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('invoice_adjustments', 'made_by_integration_key_id')) {
            Schema::table('invoice_adjustments', function (Blueprint $table): void {
                $table->foreignId('made_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('made_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE invoice_adjustments DROP CONSTRAINT IF EXISTS invoice_adjustments_one_made_by');
        DB::statement('ALTER TABLE invoice_adjustments ADD CONSTRAINT invoice_adjustments_one_made_by CHECK (made_by_person_id IS NULL OR made_by_integration_key_id IS NULL)');
    }
};
