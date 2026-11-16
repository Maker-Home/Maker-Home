<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Models\Concerns\KeptAsWritten;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\DisputeEvent;
use App\Models\PaymentReports\DisputeNote;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The payment reports part's records pass the audit census (docs/design.md AUD-9, R51): every column and
 * every reference declared, no column the database fills, no foreign key that acts; the reports that
 * matched no charge are a working table that holds no method; a dispute, its reports and its notes, and a
 * refund's lines, are kept as written; and only a failed refund says why it failed.
 */
final class PaymentReportsCensusTest extends TestCase
{
    /** The part's records. */
    private const array MODELS = [RefundOrder::class, RefundOrderLine::class, Dispute::class, DisputeEvent::class, DisputeNote::class];

    /** The part's record tables. */
    private const array TABLES = ['refund_orders', 'refund_order_lines', 'disputes', 'dispute_events', 'dispute_notes'];

    public function test_every_payment_reports_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_payment_reports_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
        $this->assertNotContains('unmatched_payment_reports', AuditedModelCensus::recordTables(), 'The reports that matched no charge are working state.');
    }

    public function test_a_kept_report_is_never_of_a_method_and_only_a_failed_refund_says_why(): void
    {
        $this->assertSame(
            "CHECK ((type = ANY (ARRAY['charge'::text, 'refund'::text, 'dispute'::text])))",
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'unmatched_payment_reports_no_method'"),
        );
        $this->assertSame(
            "CHECK (((state = 'failed'::text) = (failure_reason IS NOT NULL)))",
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'refund_orders_failed_why'"),
        );
    }

    public function test_a_kept_as_written_row_of_the_part_is_never_changed(): void
    {
        foreach ([RefundOrderLine::class, Dispute::class, DisputeEvent::class, DisputeNote::class] as $model) {
            $this->assertContains(KeptAsWritten::class, class_uses($model), $model);
        }
        $this->assertNotContains(KeptAsWritten::class, class_uses(RefundOrder::class), 'An order moves on as its refund is carried out.');
    }
}
