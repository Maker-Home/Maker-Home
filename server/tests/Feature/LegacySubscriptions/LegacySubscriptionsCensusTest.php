<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Models\Concerns\KeptAsWritten;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The legacy subscriptions part's records pass the audit census, a report is kept once as written, and a held payment
 * is assigned or given back, never both (AUD-9, AUD-1).
 */
final class LegacySubscriptionsCensusTest extends TestCase
{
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
