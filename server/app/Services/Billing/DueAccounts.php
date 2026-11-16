<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\SettingsReader;
use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Memberships\MembershipBiller;
use App\Jobs\Billing\ChargeAccount;
use App\Services\Memberships\MembershipDays;
use App\Support\Billing\BillingSettings;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Which accounts are billed today (docs/design.md PAY-6, PAY-33; decision 31 of the plan): from the hour
 * of the organization's day a setting gives, every payer any source names with something due today, or
 * due on a day the job missed and not yet invoiced, gets a job of its own that bills them for today. The
 * schedule decides what is due; this only asks it, and pushes. A payer pushed twice is billed once, by
 * the origin key of the day. What fell due and was held is written to the day's run with its reason; a
 * term not invoiced before its membership lapsed is written once, under the day it fell due.
 */
final readonly class DueAccounts
{
    /**
     * @param  BillingSchedule  $schedule  Who has something due.
     * @param  MembershipDueItems  $memberships  The memberships due and held.
     * @param  BillingRunRows  $rows  The day's run.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  The hour, and the organization's time zone.
     * @param  Dispatcher  $jobs  Pushes each payer's job.
     */
    public function __construct(
        private BillingSchedule $schedule,
        private MembershipDueItems $memberships,
        private BillingRunRows $rows,
        private MembershipDays $days,
        private SettingsReader $settings,
        private Dispatcher $jobs,
    ) {}

    /**
     * Push a job for each payer due today, once the hour has come.
     *
     * @return int How many payers were pushed: none before the hour.
     */
    public function pushDue(): int
    {
        $zone = new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        if ((int) $this->days->now()->setTimezone($zone)->format('G') < $this->settings->integer(BillingSettings::CHARGE_FROM_HOUR)) {
            return 0;
        }
        $today = $this->days->today();
        foreach ($this->memberships->heldOn($today, MembershipBiller::Here) as $held) {
            if ($held['once'] && $this->rows->of($held['writtenOn'], $held['payer']) !== null) {
                continue;
            }
            $this->rows->write($held['writtenOn'], $held['payer'], BillingRunOutcome::LeftOut, null, null, $held['why']);
        }
        $payers = $this->schedule->payersDue($today, MembershipBiller::Here);
        foreach ($payers as $payerPersonId) {
            $this->jobs->dispatch(new ChargeAccount($payerPersonId, $today));
        }

        return count($payers);
    }
}
