<?php

/*
 * A sale made at a payment company outside the member system holds where it was taken (docs/design.md
 * PAY-61, PAY-64): `channel`, `register` for the company's own register and `invoice` for one of its own
 * invoices paid there, as the payment plugin reports it, never empty and with no default, as every column of
 * a record table. The sales read in so far, with what was given back of them, are deleted, and so is each
 * plugin's mark of how far it has read them, so the next daily read reads them again with their channel.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delete the sales read in and their marks, and add the column with its check.
     */
    public function up(): void
    {
        DB::table('outside_sale_refunds')->delete();
        DB::table('outside_sales')->delete();
        DB::table('read_in_marks')->where('type', 'outsidePayments')->delete();

        Schema::table('outside_sales', function (Blueprint $table): void {
            $table->text('channel');
        });
        DB::statement("ALTER TABLE outside_sales ADD CONSTRAINT outside_sales_channel_known CHECK (channel IN ('register', 'invoice'))");
    }
};
