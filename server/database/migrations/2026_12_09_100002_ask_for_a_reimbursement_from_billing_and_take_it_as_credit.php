<?php

/*
 * Reimbursements for anyone (docs/design.md PAY-74 to PAY-77). A reimbursement request names a class only where
 * it is asked on one, so its class may be empty, and it keeps the way its person asked to be paid back, paid out
 * or credit: every request on file was asked on a class and paid out, which the column's default fills before it
 * goes. An approval writes either the line owed to the person or a credit on the ledger, never both, and the
 * request names the one it wrote: the way it was approved is worked out from which, and never stored (P6). A
 * credit is above nothing, so a request approved as credit is approved for more than nothing. A line of the type
 * reimbursement names a class only where its request does; every other line names its class. `credit_voids` is a
 * ledger table: the void of a credit a reimbursement gave, taking it back whole, one for a credit at most, by a
 * person or an integration key (exactly one of the two, API-22), only ever added to, under the ledger's guard,
 * which lets a merge move the person's column alone (PAY-5, P7). No foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let a request and a line be of no class, keep a request's way and its credit, and make the void of a credit.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE reimbursement_requests ALTER COLUMN event_id DROP NOT NULL');
        DB::statement("ALTER TABLE reimbursement_requests ADD COLUMN method text NOT NULL DEFAULT 'paidOut'");
        DB::statement('ALTER TABLE reimbursement_requests ALTER COLUMN method DROP DEFAULT');
        DB::statement("ALTER TABLE reimbursement_requests ADD CONSTRAINT reimbursement_requests_method_known CHECK (method IN ('paidOut', 'credit'))");
        Schema::table('reimbursement_requests', function (Blueprint $table): void {
            $table->foreignId('credit_id')->nullable()->unique()->constrained('credits');
        });
        DB::statement('ALTER TABLE reimbursement_requests DROP CONSTRAINT reimbursement_requests_approval_has_its_line');
        DB::statement("ALTER TABLE reimbursement_requests ADD CONSTRAINT reimbursement_requests_approval_has_its_line CHECK ((ended_as = 'approved') = ((earning_id IS NOT NULL) <> (credit_id IS NOT NULL) AND approved_amount IS NOT NULL) AND (approved_amount IS NULL OR approved_amount >= 0) AND (credit_id IS NULL OR approved_amount > 0))");

        DB::statement('ALTER TABLE instructor_earnings ALTER COLUMN event_id DROP NOT NULL');
        DB::statement("ALTER TABLE instructor_earnings ADD CONSTRAINT instructor_earnings_class_named CHECK (event_id IS NOT NULL OR type = 'reimbursement')");

        Schema::create('credit_voids', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('credit_id')->unique()->constrained('credits');
            $table->text('reason');
            $table->foreignId('voided_by_person_id')->nullable()->constrained('people');
            $table->foreignId('voided_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->timestampsTz(6);

            $table->index('voided_by_person_id');
            $table->index('voided_by_integration_key_id');
        });
        DB::statement('ALTER TABLE credit_voids ADD CONSTRAINT credit_voids_one_voided_by CHECK ((voided_by_person_id IS NULL) <> (voided_by_integration_key_id IS NULL))');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER ledger_credit_voids_only_added BEFORE UPDATE OR DELETE ON credit_voids
                FOR EACH ROW EXECUTE FUNCTION ledger_refuse_change('voided_by_person_id');
            CREATE TRIGGER ledger_credit_voids_never_emptied BEFORE TRUNCATE ON credit_voids
                FOR EACH STATEMENT EXECUTE FUNCTION ledger_refuse_change();
            SQL);
    }
};
