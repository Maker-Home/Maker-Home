<?php

/*
 * The integration key that made a refund (docs/design.md PAY-10, PAY-12, API-22): a key given the permission records a refund made outside the system, and the refund records the key. `refunds` gains `made_by_integration_key_id`, beside `made_by_person_id`, which may already be null. A refund the system records sets neither column. At most one of the two is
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
        if (! Schema::hasColumn('refunds', 'made_by_integration_key_id')) {
            Schema::table('refunds', function (Blueprint $table): void {
                $table->foreignId('made_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('made_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT IF EXISTS refunds_one_made_by');
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_one_made_by CHECK (made_by_person_id IS NULL OR made_by_integration_key_id IS NULL)');
    }
};
