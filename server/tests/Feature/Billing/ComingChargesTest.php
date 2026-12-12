<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Integrations\PluginState;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Jobs\Billing\AnnounceComingCharges;
use App\Jobs\Billing\ChargeDueAccounts;
use App\Jobs\Billing\SendBillingNotice;
use App\Models\Integrations\PluginRecord;
use App\Services\Billing\BillingNotices;
use App\Services\Billing\ComingCharges;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Payments\PaymentMethods;
use App\Support\Billing\BillingSettings;
use App\Support\Billing\CardExpiringReason;
use App\Support\Billing\RenewalComingReason;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Scheduling\SchedulableJobs;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * What is told ahead of a renewal (docs/design.md PAY-20, MSG-2, NTF-4): a yearly renewal coming, and a
 * saved card that expires before a renewal, each once for that renewal however often the job runs, each
 * with its reason checked when it is sent; a monthly renewal is not told; and a saved card that has run
 * out, once, where something would still be charged to it and its plugin can still charge it, and never
 * for a renewal by invoice. And the billing part's two jobs
 * are schedulable, on their schedules.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ComingChargesTest extends BillingTestCase
{
    #[Group('slow')]
    public function test_a_yearly_renewal_coming_is_told_once_and_a_monthly_one_is_not(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $yearly = $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), CarbonImmutable::parse($today)->subYear()->addDays(10)->format('Y-m-d'), MembershipTermDays::after($today, 9));
        $monthlyPayer = $this->payer();
        $monthly = $this->paidMembership($monthlyPayer, $this->planOf(), MembershipTermDays::monthBefore(MembershipTermDays::after($today, 10)), MembershipTermDays::after($today, 9));

        $this->announce();
        $this->announce();

        $this->assertSame([[BillingNotices::RENEWAL_COMING, $yearly->public_id, MembershipTermDays::after($today, 10)]], $this->noticesFor([$yearly->public_id, $monthly->public_id]));
        $this->runNotices([$yearly->public_id]);
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === BillingNotices::RENEWAL_COMING));
        $this->assertCount(1, $sent);
        $this->assertSame(['$300.00', MembershipTermDays::after($today, 10)], [$sent[0]['target']->parameters['amount'], $sent[0]['target']->parameters['renewsOn']]);
        $this->assertSame($payer->id, $sent[0]['target']->recipient->person?->id);
    }

    public function test_a_renewal_told_and_then_paid_for_meanwhile_no_longer_holds_its_reason(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), CarbonImmutable::parse($today)->subYear()->addDays(10)->format('Y-m-d'), MembershipTermDays::after($today, 9));
        $reason = $this->app->make(RenewalComingReason::class);
        $entry = $this->app->make(NotificationCatalogue::class)->find(BillingNotices::RENEWAL_COMING);
        $this->assertNotNull($entry);
        $target = new NotificationTarget(Recipient::person($payer), ['subjectId' => $membership->public_id, 'renewsOn' => MembershipTermDays::after($today, 10)]);

        $this->assertTrue($reason->isStillValid($entry, $target));
        $this->app->make(MembershipRepository::class)->recordPeriod($membership, MembershipTermDays::after($today, 10), MembershipTermDays::after($today, 400), MembershipWriter::Payment);
        $this->assertFalse($reason->isStillValid($entry, $target));
    }

    #[Group('slow')]
    public function test_a_saved_card_that_expires_before_a_renewal_is_announced_and_told_once(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer(null);
        $expiring = CarbonImmutable::parse($today);
        $method = $this->payments->savedMethod($payer, $this->plugin, $this->fakeMethod('succeeded', (int) $expiring->format('Y'), (int) $expiring->format('n')));
        $due = MembershipTermDays::after($today, 20);
        $this->settings->set(BillingSettings::CARD_EXPIRY_NOTICE_DAYS, 25);
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));
        $later = $this->payer(null);
        $this->payments->savedMethod($later, $this->plugin, $this->fakeMethod('succeeded'));
        $this->paidMembership($later, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));

        $this->announce();
        $this->announce();

        $this->assertSame(1, $this->hooksAbout('paymentMethod.expiring', 'paymentMethodId', $method->public_id));
        $this->assertSame([[BillingNotices::CARD_EXPIRING, $method->public_id, $due]], $this->noticesFor([$payer->public_id, $method->public_id]), 'A card that still works and expires before a renewal charged to it is told of, and nothing else is.');
        $this->assertSame(1, DB::table('coming_charge_announcements')->where('subject_id', $method->public_id)->count());
        $this->assertSame(0, DB::table('coming_charge_announcements')->whereIn('subject_id', [$this->app->make(PaymentMethods::class)->savedFor($later)?->public_id])->count(), 'A card that lasts past the renewal is not told.');

        $reason = $this->app->make(CardExpiringReason::class);
        $entry = $this->app->make(NotificationCatalogue::class)->find(BillingNotices::CARD_EXPIRING);
        $this->assertNotNull($entry);
        $target = new NotificationTarget(Recipient::person($payer), ['subjectId' => $method->public_id, 'renewsOn' => $due]);
        $this->assertTrue($reason->isStillValid($entry, $target));
        DB::transaction(function () use ($method): void {
            $this->app->make(PaymentMethods::class)->end($method, PaymentsMethodEnd::Removed);
        });
        $this->assertFalse($reason->isStillValid($entry, $target), 'A card no longer saved tells nothing.');
    }

    public function test_a_saved_card_whose_last_month_has_ended_is_told_once_where_something_would_be_charged_to_it(): void
    {
        $today = $this->billingToday();
        $ended = CarbonImmutable::parse($today)->startOfMonth()->subMonth();
        $payer = $this->payer(null);
        $method = $this->payments->savedMethod($payer, $this->plugin, $this->fakeMethod('succeeded', (int) $ended->format('Y'), (int) $ended->format('n')));
        $due = MembershipTermDays::after($today, 60);
        $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), CarbonImmutable::parse($due)->subYear()->format('Y-m-d'), MembershipTermDays::after($due, -1));
        $idle = $this->payer(null);
        $idleMethod = $this->payments->savedMethod($idle, $this->plugin, $this->fakeMethod('succeeded', (int) $ended->format('Y'), (int) $ended->format('n')));

        $this->announce();
        $this->announce();

        $this->assertSame([[BillingNotices::CARD_EXPIRED, $method->public_id, $due]], $this->noticesFor([$method->public_id, $idleMethod->public_id]), 'Told once, ahead of a renewal past the days a card about to expire is told in, and not for a card nothing would charge.');
        $this->runNotices([$method->public_id]);
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === BillingNotices::CARD_EXPIRED));
        $this->assertCount(1, $sent);
        $this->assertSame($payer->id, $sent[0]['target']->recipient->person?->id);
        $this->assertSame($due, $sent[0]['target']->parameters['renewsOn']);
    }

    public function test_a_saved_card_run_out_is_not_told_for_a_renewal_by_invoice_nor_where_its_plugin_can_no_longer_charge_it(): void
    {
        $today = $this->billingToday();
        $ended = CarbonImmutable::parse($today)->startOfMonth()->subMonth();
        $due = MembershipTermDays::after($today, 20);
        $this->settings->set(BillingSettings::CARD_EXPIRY_NOTICE_DAYS, 25);
        $byInvoice = $this->payer(null);
        $invoiced = $this->payments->savedMethod($byInvoice, $this->plugin, $this->fakeMethod('succeeded', (int) $ended->format('Y'), (int) $ended->format('n')));
        $this->app->make(RenewalsByInvoice::class)->change($this->paidMembership($byInvoice, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1)), true);
        $stopped = $this->fakePlugin();
        $unchargeable = $this->payer(null);
        $kept = $this->payments->savedMethod($unchargeable, $stopped, $this->fakeMethod('succeeded', (int) $ended->format('Y'), (int) $ended->format('n')));
        // Switched off while it keeps a method, as no admin can: written straight to its row, and the plugins
        // read again.
        DB::transaction(function () use ($stopped): void {
            $record = $this->stored(PluginRecord::class)->whereKey($stopped->recordId)->sole();
            $record->state = PluginState::Off;
            $record->save();
        });
        $this->fakePlugin();
        $this->paidMembership($unchargeable, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));

        $this->announce();

        $this->assertSame([], $this->noticesFor([$byInvoice->public_id, $invoiced->public_id]), 'A renewal by invoice is told nothing of the card.');
        $this->assertSame([[BillingNotices::NO_SAVED_METHOD, $unchargeable->public_id, $due]], $this->noticesFor([$unchargeable->public_id, $kept->public_id]), 'Its holder is told they hold no saved method that can be charged, and only that.');
    }

    public function test_a_saved_card_run_out_ahead_of_a_renewal_charged_to_it_is_told_as_run_out_and_not_as_about_to_expire(): void
    {
        $today = $this->billingToday();
        $ended = CarbonImmutable::parse($today)->startOfMonth()->subMonth();
        $due = MembershipTermDays::after($today, 10);
        $this->settings->set(BillingSettings::CARD_EXPIRY_NOTICE_DAYS, 14);
        $payer = $this->payer(null);
        $method = $this->payments->savedMethod($payer, $this->plugin, $this->fakeMethod('succeeded', (int) $ended->format('Y'), (int) $ended->format('n')));
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($due, -1));

        $this->announce();

        $this->assertSame([[BillingNotices::CARD_EXPIRED, $method->public_id, $due]], $this->noticesFor([$payer->public_id, $method->public_id]));
        $this->assertSame(0, $this->hooksAbout('paymentMethod.expiring', 'paymentMethodId', $method->public_id));
    }

    public function test_the_billing_jobs_are_schedulable_hourly_and_daily(): void
    {
        $jobs = $this->app->make(SchedulableJobs::class)->all();
        $this->assertContains(ChargeDueAccounts::class, $jobs);
        $this->assertContains(AnnounceComingCharges::class, $jobs);
        $expressions = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (in_array($event->description, [ChargeDueAccounts::key(), AnnounceComingCharges::key()], true)) {
                $expressions[$event->description] = $event->expression;
            }
        }
        $this->assertSame([ChargeDueAccounts::key() => '0 * * * *', AnnounceComingCharges::key() => '0 0 * * *'], $expressions);
        $this->assertSame([[], []], [ChargeDueAccounts::parameters(), AnnounceComingCharges::parameters()]);
    }

    /**
     * Run the daily announcer, as the scheduler does.
     */
    private function announce(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:billing.announceComingCharges'), fn (): array => $this->app->make(ComingCharges::class)->announce());
    }

    /**
     * The billing notices waiting on the job queue about some subjects, in the order they were pushed.
     *
     * @param  list<string>  $subjectIds  The subjects' public ids.
     * @return list<array{0: string, 1: string, 2: string}> Each notice's key, subject and day.
     */
    private function noticesFor(array $subjectIds): array
    {
        $found = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%SendBillingNotice%')->orderBy('id')->get(['payload']) as $row) {
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendBillingNotice::class]]);
            if ($command instanceof SendBillingNotice && in_array($command->subjectId, $subjectIds, true)) {
                $found[] = [$command->notice, $command->subjectId, $command->renewsOn];
            }
        }

        return $found;
    }

    /**
     * Work the billing notices waiting about some subjects, as the worker would.
     *
     * @param  list<string>  $subjectIds  The subjects' public ids.
     */
    private function runNotices(array $subjectIds): void
    {
        foreach (DB::table('jobs')->where('payload', 'like', '%SendBillingNotice%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendBillingNotice::class]]);
            if ($command instanceof SendBillingNotice && in_array($command->subjectId, $subjectIds, true)) {
                DB::table('jobs')->where('id', $row->id)->delete();
                $command->handle($this->app->make(BillingNotices::class));
            }
        }
    }
}
