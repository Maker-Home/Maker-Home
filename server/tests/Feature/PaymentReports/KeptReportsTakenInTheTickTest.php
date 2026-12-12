<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Jobs\PaymentReports\MatchKeptPaymentReports;
use App\Models\PaymentReports\Dispute;
use App\Services\PaymentReports\KeptPaymentReports;
use App\Support\Memberships\Money;
use Tests\Support\Scheduling\RunsTheTick;

/**
 * A kept payment report taken again in the built-in schedule's own tick, with nobody acting (docs/design.md
 * OPS-12, AUD-1, INT-16): a dispute of a charge that succeeded, kept while it matched nothing, is recorded
 * by the job that takes kept reports again, and the job leaves nobody acting behind it.
 */
final class KeptReportsTakenInTheTickTest extends PaymentReportsTestCase
{
    use RunsTheTick;

    public function test_a_kept_dispute_is_recorded_by_the_tick_with_nobody_acting(): void
    {
        ['charge' => $charge, 'plugin' => $plugin] = $this->paid();
        $providerReference = 'fake-dp-'.$charge->public_id;
        $this->app->make(KeptPaymentReports::class)->keep($plugin, new PaymentReport(PaymentReportType::Dispute, $providerReference, new \DateTimeImmutable('-1 minute'), chargeProviderReference: 'fake-ch-'.$charge->public_id, amount: new Money(1800, self::CURRENCY), disputeStatus: PaymentDisputeState::Opened));

        $outcome = $this->tickWithNobodyActing(MatchKeptPaymentReports::class);

        $this->assertTrue($outcome['ran'], 'The tick ran the job.');
        $this->assertNull($outcome['failure'], 'The job did not fail: '.$outcome['failure']?->getMessage());
        $this->assertFalse($outcome['leftActing'], 'The job leaves nobody acting.');
        $this->assertSame(1, $this->stored(Dispute::class)->where('provider_reference', $providerReference)->count(), 'The kept dispute is recorded.');
    }
}
