<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Models\Concerns\KeptAsWritten;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The legacy subscriptions part's records pass the audit census (docs/design.md AUD-9, R51): every column
 * and every reference declared, no column the database fills, no foreign key that acts; a report is kept
 * as written and kept once; and a held payment is assigned or given back, never both.
 */
final class LegacySubscriptionsCensusTest extends TestCase
{
    /** The part's records. */
    private const array MODELS = [LegacySubscription::class, LegacySubscriptionReport::class, HeldPayment::class];

    /** The part's record tables. */
    private const array TABLES = ['legacy_subscriptions', 'legacy_subscription_reports', 'held_payments'];

    public function test_every_legacy_subscriptions_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_legacy_subscriptions_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_report_is_kept_as_written_and_once_and_a_held_payment_is_assigned_or_given_back_never_both(): void
    {
        $this->assertContains(KeptAsWritten::class, class_uses(LegacySubscriptionReport::class));
        $this->assertNotContains(KeptAsWritten::class, class_uses(LegacySubscription::class), 'A subscription takes its id, a move and an end.');
        $this->assertStringContainsString('UNIQUE INDEX legacy_subscription_reports_once', (string) DB::scalar("select indexdef from pg_indexes where indexname = 'legacy_subscription_reports_once'"));
        $this->assertSame(
            'CHECK (((assigned_payment_id IS NULL) OR (given_back_at IS NULL)))',
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'held_payments_once'"),
        );
    }
}
