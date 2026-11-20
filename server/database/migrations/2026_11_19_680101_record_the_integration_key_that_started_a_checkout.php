<?php

/*
 * The integration key that started a checkout (docs/design.md PAY-2, API-22): a key given the permission
 * starts a checkout of invoices as an admin does, and the checkout records the key, which the charge its
 * completion orders names in turn. `checkouts` gains `started_by_integration_key_id`, beside
 * `started_by_person_id`, which may already be null: a visitor's checkout of a purchase names nobody. At
 * most one of the two is set. Every row on file keeps its person and names no key. No foreign key acts
 * (R51). Safe to run again.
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
        if (! Schema::hasColumn('checkouts', 'started_by_integration_key_id')) {
            Schema::table('checkouts', function (Blueprint $table): void {
                $table->foreignId('started_by_integration_key_id')->nullable()->constrained('integration_keys');
                $table->index('started_by_integration_key_id');
            });
        }
        DB::statement('ALTER TABLE checkouts DROP CONSTRAINT IF EXISTS checkouts_one_started_by');
        DB::statement('ALTER TABLE checkouts ADD CONSTRAINT checkouts_one_started_by CHECK (started_by_person_id IS NULL OR started_by_integration_key_id IS NULL)');
    }
};
