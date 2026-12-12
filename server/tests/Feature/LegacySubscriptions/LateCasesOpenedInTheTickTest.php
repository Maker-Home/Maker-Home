<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Recovery\RecoveryCause;
use App\Jobs\LegacySubscriptions\OpenLateLegacySubscriptionCases;
use App\Models\Recovery\RecoveryCase;
use App\Services\LegacySubscriptions\LegacySubscriptionReportTaker;
use App\Services\LegacySubscriptions\LegacySubscriptionsNotPaid;
use App\Services\Recovery\RecoveryCaseService;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Scheduling\RunsTheTick;

/**
 * A legacy subscription's payment that did not come, found by the daily job in the built-in schedule's own
 * tick, with nobody acting (docs/design.md OPS-12, AUD-1, PAY-58): past the setting's days late, the job
 * opens the case of a subscription not paid, and it leaves nobody acting behind it.
 */
final class LateCasesOpenedInTheTickTest extends LegacySubscriptionsTestCase
{
    use RunsTheTick;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(RecoveryCaseRepository::class, $this->app->make(RecoveryCaseService::class));
        foreach ([LegacySubscriptionsNotPaid::class, LegacySubscriptionReportTaker::class] as $service) {
            $this->app->forgetInstance($service);
        }
    }

    public function test_a_late_payment_opens_its_case_in_the_tick_with_nobody_acting(): void
    {
        ['membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();
        $this->send($this->paymentReport('I-SUB-TICK', 'PAY-TICK', 2500, $email));
        $expected = (new \DateTimeImmutable($today, new \DateTimeZone('UTC')))->modify('+1 month')->format('Y-m-d');
        $this->onDay(MembershipTermDays::after($expected, LegacySubscriptionSettings::DEFAULT_LATE_DAYS));
        $this->app->forgetInstance(LegacySubscriptionsNotPaid::class);

        $outcome = $this->tickWithNobodyActing(OpenLateLegacySubscriptionCases::key());

        $this->assertTrue($outcome['ran'], 'The tick ran the job.');
        $this->assertNull($outcome['failure'], 'The job did not fail: '.$outcome['failure']?->getMessage());
        $this->assertFalse($outcome['leftActing'], 'The job leaves nobody acting.');
        $this->assertSame(RecoveryCause::SubscriptionNotPaid, $this->stored(RecoveryCase::class)->where('for_record', $membership->public_id)->sole()->cause);
    }
}
