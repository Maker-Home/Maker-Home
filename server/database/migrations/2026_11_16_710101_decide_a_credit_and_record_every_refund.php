<?php

/*
 * Four fixes to the ledger (docs/design.md PAY-5, PAY-10, PAY-11, PAY-41, P7).
 *
 * A payment kept as credit awaiting a decision is decided by a new row. A release (`credit_releases`, a
 * ledger row) lets the credit be spent by the payer, once for a credit, with why and the admin who released
 * it. A refund may take money back of a credit a payment left as well as of the lines it paid: what it took
 * of each credit is a row of its own (`refund_credits`, a ledger row). An order to refund a payment that
 * paid no line keeps what it takes of that payment's credit (`refund_orders.credit_amount`).
 *
 * Every refund the payment company makes is on the ledger, a lost dispute among them. A refund names the
 * dispute it answers (`refunds.dispute_id`), and keeps what neither the lines nor the payment's credit
 * could take (`refunds.unapplied_amount`), so a refund that went back is always recorded whole. A refund
 * recorded by hand keeps the day the money went back (`refunds.given_back_on`). Every refund and order
 * written before this change took nothing of a credit and left nothing unapplied, so each is given nothing.
 *
 * The ledger is only added to, by the database as well as by its models: a trigger on each of its fourteen
 * tables refuses a delete and an emptying of the table, and an update of any column but those that name a
 * person, which a merge moves, and the moment the row was last changed, which moves with them.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Each ledger table, with the columns naming a person that a merge may move. */
    private const array LEDGER_TABLES = [
        'invoices' => ['payer_person_id', 'raised_by_person_id'],
        'invoice_lines' => [],
        'invoice_line_price_changes' => [],
        'invoice_line_taxes' => [],
        'invoice_adjustments' => ['made_by_person_id'],
        'payments' => ['payer_person_id', 'recorded_by_person_id'],
        'payment_allocations' => [],
        'credits' => ['payer_person_id'],
        'credit_releases' => ['released_by_person_id'],
        'refunds' => ['made_by_person_id'],
        'refund_lines' => [],
        'refund_credits' => [],
        'credit_payout_orders' => ['payer_person_id', 'ordered_by_person_id'],
        'credit_payouts' => ['confirmed_by_person_id'],
    ];

    /**
     * Make the two tables, add the columns, and put the refusing trigger on every ledger table.
     */
    public function up(): void
    {
        Schema::create('credit_releases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('credit_id')->unique()->constrained('credits');
            $table->text('reason');
            $table->foreignId('released_by_person_id')->constrained('people');
            $table->timestampsTz(6);
        });

        Schema::create('refund_credits', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('refund_id')->constrained('refunds');
            $table->foreignId('credit_id')->constrained('credits');
            $table->bigInteger('amount');
            $table->timestampsTz(6);

            $table->index('refund_id');
            $table->index('credit_id');
        });
        DB::statement('ALTER TABLE refund_credits ADD CONSTRAINT refund_credits_amount_above_nothing CHECK (amount > 0)');

        Schema::table('refunds', function (Blueprint $table): void {
            $table->foreignId('dispute_id')->nullable()->constrained('disputes');
            $table->date('given_back_on')->nullable();
        });
        // Each refund written before took everything it gave back of lines; the default fills them and goes.
        DB::statement('ALTER TABLE refunds ADD COLUMN unapplied_amount bigint NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE refunds ALTER COLUMN unapplied_amount DROP DEFAULT');
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_unapplied_not_negative CHECK (unapplied_amount >= 0)');
        DB::statement('ALTER TABLE refund_orders ADD COLUMN credit_amount bigint NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE refund_orders ALTER COLUMN credit_amount DROP DEFAULT');
        DB::statement('ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_credit_amount_not_negative CHECK (credit_amount >= 0)');

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION ledger_refuse_change() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                movable text[] := TG_ARGV || ARRAY['updated_at'];
            BEGIN
                IF TG_OP = 'UPDATE' AND (to_jsonb(OLD) - movable) = (to_jsonb(NEW) - movable) THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'The ledger table % is only ever added to: a correction is a new row (P7).', TG_TABLE_NAME
                    USING ERRCODE = 'insufficient_privilege';
            END
            $$;
            SQL);
        foreach (self::LEDGER_TABLES as $table => $personColumns) {
            $arguments = implode(', ', array_map(static fn (string $column): string => "'{$column}'", $personColumns));
            DB::unprepared(<<<SQL
                CREATE TRIGGER ledger_{$table}_only_added BEFORE UPDATE OR DELETE ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION ledger_refuse_change({$arguments});
                CREATE TRIGGER ledger_{$table}_never_emptied BEFORE TRUNCATE ON {$table}
                    FOR EACH STATEMENT EXECUTE FUNCTION ledger_refuse_change();
                SQL);
        }
    }
};
