<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\PersonMerger;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The ledger is only added to, by the database as well as by its models (docs/design.md PAY-5, P7): a
 * statement that the application's guard lets through, as a migration's does, cannot change an amount,
 * delete a row or empty a table of the ledger; the one change a row is ever given, a merge moving the
 * column that names a person, still passes.
 */
final class LedgerOnlyAddedTest extends LedgerTestCase
{
    /** The fifteen tables of the ledger's rows. */
    private const array TABLES = ['invoices', 'invoice_lines', 'invoice_line_price_changes', 'invoice_line_taxes', 'invoice_adjustments', 'payments', 'payment_allocations', 'credits', 'credit_releases', 'credit_voids', 'refunds', 'refund_lines', 'refund_credits', 'credit_payout_orders', 'credit_payouts'];

    public function test_a_statement_in_a_migration_cannot_change_or_delete_a_ledger_row_or_empty_a_table(): void
    {
        $payment = $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [1500]));
        $window = $this->app->make(MigrationWindow::class);

        foreach (['UPDATE payments SET amount = amount + 1 WHERE id = ?', 'UPDATE payments SET note = \'changed\' WHERE id = ?', 'DELETE FROM payment_allocations WHERE payment_id = ?', 'DELETE FROM payments WHERE id = ?'] as $statement) {
            $this->assertRefused(fn (): int => $window->during(fn (): int => DB::affectingStatement($statement, [$payment->id])), $statement);
        }
        foreach (self::TABLES as $table) {
            $this->assertRefused(fn (): mixed => DB::transaction(fn (): int => $window->during(fn (): int => (int) DB::unprepared("TRUNCATE {$table} CASCADE"))), "TRUNCATE {$table}");
        }

        $this->assertSame(1500, $this->stored(Payment::class)->whereKey($payment->id)->sole()->amount);
    }

    public function test_every_ledger_table_carries_the_refusal(): void
    {
        $guarded = array_map(static fn (mixed $table): string => (string) $table, DB::table('information_schema.triggers')->where('trigger_name', 'like', 'ledger_%_only_added')->distinct()->orderBy('event_object_table')->pluck('event_object_table')->all());

        $this->assertEqualsCanonicalizing(self::TABLES, $guarded);
    }

    public function test_a_merge_still_moves_the_payer_of_a_ledger_row(): void
    {
        $merged = $this->people->person();
        $kept = $this->people->person();
        $invoice = $this->ledgerRows->invoice($merged, [700]);
        $payment = $this->ledgerRows->pay($invoice);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame([$kept->id, $kept->id], [$this->stored(Invoice::class)->whereKey($invoice->id)->sole()->payer_person_id, $this->stored(Payment::class)->whereKey($payment->id)->sole()->payer_person_id]);
    }

    /**
     * Assert that the database refused a statement because the ledger is only added to.
     *
     * @param  \Closure(): mixed  $attempt  The statement.
     * @param  string  $way  What is tried, for the failure message.
     */
    private function assertRefused(\Closure $attempt, string $way): void
    {
        try {
            $attempt();
            $this->fail("The database let through: {$way}");
        } catch (QueryException $refusal) {
            $this->assertStringContainsString('only ever added to', $refusal->getMessage(), $way);
        }
    }
}
