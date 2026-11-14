<?php

/*
 * A credit can give back what was paid of a line (docs/design.md PAY-5, PAY-41, P7): when a line is voided,
 * what a payment, a credit or a line that gives back paid of it beyond what the line still stands at comes
 * back to the payer as a credit, a new row that names the line it gives back of. What was paid of a line is
 * then what was allocated to it less what such credits gave back, so a voided line no longer reads as paid
 * and its money is not lost. Which line a credit gives back of is a new fact that nothing else records: the
 * payment or the line that gives back that paid it is named, as before, by the credit's own columns.
 *
 * The reference acts on nothing, as every record table's does (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and its index.
     */
    public function up(): void
    {
        Schema::table('credits', function (Blueprint $table): void {
            $table->foreignId('given_back_of_line_id')->nullable()->constrained('invoice_lines');
            $table->index('given_back_of_line_id');
        });
    }
};
