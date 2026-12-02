<?php

/*
 * What the import brings of a membership's history and of the source's refunds (docs/design.md R494,
 * R498): a paid span may be marked as a term the import worked out from the source's paid membership
 * invoices (`invoices`) or from the payment company's record of a legacy subscription's payments
 * (`companyPayments`), and a refund carries whether an import brought it (`refunds.brought_by_import`).
 * The mark has no default, as no ledger column has, so it is added to a table with no refund in it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Widen what may record a paid span, and add the refund's mark.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE membership_periods DROP CONSTRAINT membership_periods_source_known');
        DB::statement("ALTER TABLE membership_periods ADD CONSTRAINT membership_periods_source_known CHECK (recorded_by IN ('payment', 'import', 'assignment', 'invoices', 'companyPayments'))");
        Schema::table('refunds', function (Blueprint $table): void {
            $table->boolean('brought_by_import');
        });
    }
};
