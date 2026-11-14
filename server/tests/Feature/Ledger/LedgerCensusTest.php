<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The ledger's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and an allocation is paid
 * from exactly one source.
 */
final class LedgerCensusTest extends TestCase
{
    /** The part's records. */
    private const array MODELS = [Invoice::class, InvoiceLine::class, InvoiceLinePriceChange::class, InvoiceLineTax::class, InvoiceAdjustment::class, Payment::class, PaymentAllocation::class, Credit::class, Refund::class, RefundLine::class, CreditPayoutOrder::class, CreditPayout::class];

    /** The part's record tables. */
    private const array TABLES = ['invoices', 'invoice_lines', 'invoice_line_price_changes', 'invoice_line_taxes', 'invoice_adjustments', 'payments', 'payment_allocations', 'credits', 'refunds', 'refund_lines', 'credit_payout_orders', 'credit_payouts'];

    public function test_every_ledger_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_ledger_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_an_allocation_is_paid_from_exactly_one_source(): void
    {
        $definition = DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'payment_allocations_one_source'");

        $this->assertSame('CHECK ((num_nonnulls(payment_id, credit_id, from_line_id) = 1))', $definition);
    }
}
