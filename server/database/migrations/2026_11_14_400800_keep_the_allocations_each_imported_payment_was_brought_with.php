<?php

/*
 * What an imported payment was allocated to at its source when it was brought (docs/design.md MIG-2,
 * MIG-3): the source's ids of the invoices it paid, in order, each with the amount the source allocated
 * to it where the source gives one, so a later run that finds the source has allocated it otherwise lists
 * it, and never rewrites a row of the ledger. A payment brought before this has none, and is compared on
 * its other facts alone. The payment company's id is indexed, so a run finds a payment the source holds
 * under two ids before it brings the second. A column of a record: no default, written through the audit
 * path.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and the index.
     */
    public function up(): void
    {
        Schema::table('imported_payment_details', function (Blueprint $table): void {
            $table->jsonb('source_allocations')->nullable();
            $table->index('company_reference');
        });
    }
};
