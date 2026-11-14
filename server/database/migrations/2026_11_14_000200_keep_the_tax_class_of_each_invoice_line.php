<?php

/*
 * The tax class a line of an invoice was priced in, where the thing it bills set it apart from its kind's
 * class (docs/design.md PAY-67).
 *
 * invoice_lines.tax_class_key: the key of the class the price quote was given for the line, as the due
 * item carried it; null for a line priced in its kind's class. The ledger writes what the price gives and
 * never looks the class up: the taxes charged are the line's invoice_line_taxes rows, by name and rate,
 * so a class changed or renamed later never changes what a line was charged.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Give each line of an invoice the tax class it was set apart in.
     */
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->text('tax_class_key')->nullable();
        });
    }
};
