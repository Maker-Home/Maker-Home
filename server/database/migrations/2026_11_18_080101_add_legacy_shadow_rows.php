<?php

/*
 * What a report of a subscription a payment company runs itself would have done, while the import source
 * still bills the membership it pays for (docs/design.md MIG-37): `legacy_shadow_rows`, a working table
 * (D154), so that what the listener would have recorded can be set beside the source through a full
 * monthly cycle before the switch. A row writes nothing to the ledger and acts on nothing.
 *
 * Each row names the subscription by its public id, the report it follows by its public id where one
 * did (a payment that did not come has none), what would have been done, the amount where there is one,
 * the day it would have taken effect and when the row was written. One report, or one day a payment was
 * expected, writes one row of each type, which a unique index holds.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('legacy_shadow_rows', function (Blueprint $table): void {
            $table->id();
            $table->text('legacy_subscription_id');
            $table->text('legacy_subscription_report_id')->nullable();
            $table->text('type');
            $table->bigInteger('amount')->nullable();
            $table->text('currency')->nullable();
            $table->date('on_day');
            $table->timestampTz('written_at', 6);

            $table->index(['legacy_subscription_id', 'on_day']);
        });
        DB::statement("CREATE UNIQUE INDEX legacy_shadow_rows_once ON legacy_shadow_rows (legacy_subscription_id, type, on_day, coalesce(legacy_subscription_report_id, ''))");
        DB::statement("ALTER TABLE legacy_shadow_rows ADD CONSTRAINT legacy_shadow_rows_type CHECK (type IN ('paymentRecorded', 'refundRecorded', 'caseOpened', 'ended'))");
        DB::statement("ALTER TABLE legacy_shadow_rows ADD CONSTRAINT legacy_shadow_rows_amount CHECK ((amount IS NULL) = (currency IS NULL) AND (amount IS NULL OR amount >= 0) AND (currency IS NULL OR currency ~ '^[A-Z]{3}$'))");
    }
};
