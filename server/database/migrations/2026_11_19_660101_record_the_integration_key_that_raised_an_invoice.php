<?php

/*
 * The integration key that raised an invoice by hand (docs/design.md PAY-5, API-22): a key given the permission raises one, and the invoice records the key. `invoices` gains `raised_by_integration_key_id`, beside `raised_by_person_id`, which may already be null. An invoice the system raises sets neither column. At most one of the two is
 * set. Every row on file keeps its person and names no key. No foreign key acts (R51). Safe to run again.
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
        if (! Schema::hasColumn('invoices', 'raised_by_integration_key_id')) {
            Schema::table('invoices', function (Blueprint $table): void {
                $table->foreignId('raised_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('raised_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT IF EXISTS invoices_one_raised_by');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_one_raised_by CHECK (raised_by_person_id IS NULL OR raised_by_integration_key_id IS NULL)');
    }
};
