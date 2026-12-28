<?php

/*
 * The thorough sync (MIG-3, PAY-5, P7). `payment_voids` is a ledger table: the void of a payment an import
 * brought whose record the source deleted, one for a payment at most, after which the payment pays nothing.
 * The system writes it, naming nobody; a person and an integration key are never both named (API-22). It is only
 * ever added to, under the ledger's guard, which lets a merge move the person's column alone. No foreign key
 * acts (R51). A link from a source's record can end because the source stopped giving the record, and no
 * link ends as settled by hand. A run's line has one mark, whether it is a record not placed.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the void of a payment, let a link end as gone and not as settled, and drop a line's gone mark.
     */
    public function up(): void
    {
        Schema::create('payment_voids', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payment_id')->unique()->constrained('payments');
            $table->text('reason');
            $table->foreignId('voided_by_person_id')->nullable()->constrained('people');
            $table->foreignId('voided_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampsTz(6);

            $table->index('voided_by_person_id');
            $table->index('voided_by_integration_key_id');
        });
        DB::statement('ALTER TABLE payment_voids ADD CONSTRAINT payment_voids_one_voided_by CHECK (voided_by_person_id IS NULL OR voided_by_integration_key_id IS NULL)');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER ledger_payment_voids_only_added BEFORE UPDATE OR DELETE ON payment_voids
                FOR EACH ROW EXECUTE FUNCTION ledger_refuse_change('voided_by_person_id');
            CREATE TRIGGER ledger_payment_voids_never_emptied BEFORE TRUNCATE ON payment_voids
                FOR EACH STATEMENT EXECUTE FUNCTION ledger_refuse_change();
            SQL);

        DB::statement('ALTER TABLE import_links DROP CONSTRAINT import_links_end_known');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_end_known CHECK ((ended_at IS NULL) = (end_type IS NULL) AND (end_type IS NULL OR end_type IN ('undone', 'leftHousehold', 'movedPlan', 'notInForce', 'gone')))");

        Schema::table('import_unplaced_records', function (Blueprint $table): void {
            $table->dropColumn('gone');
        });
    }
};
