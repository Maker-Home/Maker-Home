<?php

/*
 * What an import source gives of a payment beyond what the ledger keeps (docs/design.md MIG-2, PAY-1):
 * the payment company's own id for it and the last four digits of the card, each where the source has
 * them, for the payment the import brought. A record, audited, with a public id; no column has a default
 * and no foreign key acts by itself (R51). Of a card nothing but the last four digits is ever kept.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and the check that holds a card to its last four digits.
     */
    public function up(): void
    {
        Schema::create('imported_payment_details', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payment_id')->unique()->constrained('payments');
            $table->text('company_reference')->nullable();
            $table->text('card_last_digits')->nullable();
            $table->timestampsTz(6);
        });
        DB::statement("ALTER TABLE imported_payment_details ADD CONSTRAINT imported_payment_details_last_digits_only CHECK (card_last_digits IS NULL OR card_last_digits ~ '^[0-9]{4}$')");
    }
};
