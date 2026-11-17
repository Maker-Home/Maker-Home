<?php

/*
 * A line can give back part of a line already charged (docs/design.md PAY-42, PAY-16, P6, P7): the credit
 * line of a change of plan gives back the unused days of the term's line, or of the charge line of a change
 * made earlier in the same term. Which line it gives back part of is a new fact that nothing else records,
 * so the new line names it, written when the line is raised and never changed.
 *
 * invoice_lines.gives_back_of_line_id: the line this line gives back part of; null for any other line. What a
 * line still stands at is worked out from the lines that name it, less their voids, and nothing is stored.
 * No row needs filling in: every line raised before gave back part of no line it names.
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
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->foreignId('gives_back_of_line_id')->nullable()->constrained('invoice_lines');
            $table->index('gives_back_of_line_id');
        });
    }
};
