<?php

/*
 * An invoice and a payment keep their payer's legal name as it was when each was written (docs/design.md
 * MEM-13, PAY-5, P7). Each is a document of its moment: a later change of the person's legal name, an ID
 * check that locks it, or a merge that moves the row to the person kept, changes no invoice or payment
 * already written. So `invoices` and `payments` each gain `payer_legal_name`, which the ledger writes in
 * the statement that writes the row, and which every answer and report of the name reads. The ledger's
 * trigger that refuses a change to a written row holds it as it holds every column but those that name a
 * person.
 *
 * No row written before is changed: the ledger is only added to, so such a row keeps no name, null, and is
 * read with the legal name of the person it was written for as it is now; so is a row that older code still
 * running while the update finishes writes without the name. Run again, it changes nothing.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The column each table gains. */
    private const string COLUMN = 'payer_legal_name';

    /** The tables that keep it. */
    private const array TABLES = ['invoices', 'payments'];

    /**
     * Add the column to both tables.
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, self::COLUMN)) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->text(self::COLUMN)->nullable();
                });
            }
        }
    }
};
