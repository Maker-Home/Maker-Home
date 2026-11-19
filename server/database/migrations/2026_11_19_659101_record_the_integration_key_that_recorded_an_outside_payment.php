<?php

/*
 * The integration key that recorded a payment made outside the system (docs/design.md PAY-12, API-22): a key given the permission records one, and the payment records the key. `payments` gains `recorded_by_integration_key_id`, beside `recorded_by_person_id`, which may already be null. A payment the system records sets neither column. At most one of the two is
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
        if (! Schema::hasColumn('payments', 'recorded_by_integration_key_id')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->foreignId('recorded_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('recorded_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_one_recorded_by');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_one_recorded_by CHECK (recorded_by_person_id IS NULL OR recorded_by_integration_key_id IS NULL)');
    }
};
