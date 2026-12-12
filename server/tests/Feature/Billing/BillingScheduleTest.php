<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Billing\AccountBillingDay;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Payments\Charge;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\MembershipDueItems;
use App\Services\Billing\RenewalCases;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Ledger\LedgerNotices;
use App\Services\People\SignInAddressService;
use App\Support\Billing\BillingDay;
use App\Support\Billing\BillingRun;
use App\Support\Billing\BillingSettings;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Stubs\RenewalHolds;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * The billing schedule through the whole of its run (docs/design.md PAY-6, PAY-7, PAY-8, PAY-13, PAY-33,
 * PAY-41, MEM-11, MIG-14, MIG-27; decisions 30 and 31 of the plan), with the clock moved and never waited
 * for: a year of monthly renewals on the right days, the 31st included; dues and a tote in one charge
 * and one receipt; a yearly member's tote charged alone in the other eleven months; a day the job missed
 * billed once by the next run; a saved method at a plugin with every column of the payment settings at No
 * charged by the run and its membership renewed; the same run made twice moving money once; a membership the import source
 * bills, one assigned without charge and one whose last term is unpaid never invoiced; one held and one
 * renewing by invoice; credit spent before the payment company is asked; and a refused price leaving no
 * invoice, no job and no hook.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class BillingScheduleTest extends BillingTestCase
{
    #[Group('slow')]
    public function test_a_monthly_member_from_the_31st_is_charged_twelve_times_each_on_its_billing_day(): void
    {
        $first = self::next31st(CarbonImmutable::now()->addDay()->format('Y-m-d'));
        $billingDay = new BillingDay($first);
        $this->onDay($first);
        $payer = $this->payer();
        $plan = $this->planOf();
        $membership = $this->paidMembership($payer, $plan, $first, MembershipTermDays::lastOf($billingDay, $first));
        $this->assertSame($first, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->sole()->counted_from, 'The first term began the billing day.');
        $this->assertSame(0, $this->hooksAbout('membership.renewed', 'membershipId', $membership->public_id), 'A first term is no renewal.');

        for ($month = 1; $month <= 12; $month++) {
            $due = $billingDay->monthsAfter($first, $month);
            $this->onDay(MembershipTermDays::before($due));
            $this->runHour();
            $this->assertCount($month - 1, $this->renewals($payer), "Nothing is charged the day before {$due}.");
            $this->onDay($due);
            $this->runHour();
            $renewals = $this->renewals($payer);
            $this->assertCount($month, $renewals, "The renewal of {$due} is invoiced.");
            $line = $this->linesOf($renewals[$month - 1])[0];
            $this->assertSame([$due, MembershipTermDays::lastOf($billingDay, $due), 2500], [$line->term_starts_on, $line->term_ends_on, $line->amount]);
        }

        $charges = $this->stored(Charge::class)->where('person_id', $payer->id)->orderBy('id')->get();
        $this->assertCount(12, $charges);
        foreach ($charges as $charge) {
            $this->assertSame([PaymentsChargeOrigin::Renewal, PaymentsChargeState::Succeeded, false], [$charge->origin, $charge->state, $charge->payer_present]);
        }
        $this->assertSame(12, $this->hooksAbout('membership.renewed', 'membershipId', $membership->public_id));
        $this->assertSame(MembershipTermDays::lastOf($billingDay, $billingDay->monthsAfter($first, 12)), $this->app->make(MembershipRepository::class)->getPaidThrough($this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderByDesc('id')->first() ?? throw new \LogicException('No span.')));
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count(), 'The billing day never moves.');
    }

    public function test_dues_and_a_monthly_tote_are_one_charge_and_one_receipt(): void
    {
        $today = $this->billingToday();
        $this->onDay($today);
        $totes = $this->totes();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $totes->fallsDue($payer->public_id, $due, new DueItem(InvoiceLineType::ItemTerm, 'sampleTote', 'A tote, one month', new Money(700, self::CURRENCY), new LineTerm($due, MembershipTermDays::lastOf($billingDay, $due))));

        $this->onDay($due);
        $this->runHour();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals);
        $this->assertSame([InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm], array_map(static fn (InvoiceLine $line): InvoiceLineType => $line->type, $this->linesOf($renewals[0])));
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $this->assertSame([3200, PaymentsChargeState::Succeeded], [$charge->amount, $charge->state]);
        $this->assertSame(2, $this->stored(Payment::class)->where('payer_person_id', $payer->id)->count(), 'The join\'s payment and one receipt for both.');
    }

    #[Group('slow')]
    public function test_a_yearly_member_s_monthly_tote_is_charged_alone_in_the_eleven_months_the_membership_is_not_due(): void
    {
        $today = $this->billingToday();
        $this->onDay($today);
        $totes = $this->totes();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), $today, MembershipTermDays::lastOfYear($billingDay, $today));

        for ($month = 1; $month <= 12; $month++) {
            $due = $billingDay->monthsAfter($today, $month);
            $totes->fallsDue($payer->public_id, $due, new DueItem(InvoiceLineType::ItemTerm, 'sampleTote', 'A tote, one month', new Money(700, self::CURRENCY), new LineTerm($due, MembershipTermDays::lastOf($billingDay, $due))));
            $this->onDay($due);
            $this->runHour();
        }

        $charges = array_map(static fn (Charge $charge): int => $charge->amount, $this->stored(Charge::class)->where('person_id', $payer->id)->orderBy('id')->get()->all());
        $this->assertSame([...array_fill(0, 11, 700), 30700], $charges);
    }

    public function test_a_day_the_job_missed_is_charged_once_by_the_next_run(): void
    {
        $today = $this->billingToday();
        $this->onDay($today);
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);

        $this->onDay(MembershipTermDays::after($due, 2));
        $this->runHour();
        $this->onDay(MembershipTermDays::after($due, 3));
        $this->runHour();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals);
        $this->assertSame($due, $this->linesOf($renewals[0])[0]->term_starts_on, 'The term starts on the billing day it was due, not the day it was billed.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_a_saved_method_at_a_plugin_with_every_column_at_no_is_charged_by_the_run_and_the_membership_renews(): void
    {
        $today = $this->billingToday();
        $this->onDay($today);
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        GivenPaymentPluginUses::remove($this->settings, $this->plugin);
        $due = $billingDay->monthsAfter($today, 1);

        $this->onDay($due);
        $this->runHour();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals);
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $this->assertSame([PaymentsChargeOrigin::Renewal, PaymentsChargeState::Succeeded, $this->plugin->recordId], [$charge->origin, $charge->state, $charge->plugin_id], 'The method is charged at the plugin that keeps it.');
        $this->assertSame(1, $this->hooksAbout('membership.renewed', 'membershipId', $membership->public_id), 'The membership renews.');
    }

    public function test_nothing_is_charged_before_the_hour_the_setting_gives(): void
    {
        $today = $this->billingToday();
        $this->onDay($today);
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $this->settings->set(BillingSettings::CHARGE_FROM_HOUR, self::HOUR + 1);

        $this->onDay($due);
        $this->runHour();
        $this->assertCount(0, $this->renewals($payer));

        $this->travel(1)->hours();
        $this->runHour();
        $this->assertCount(1, $this->renewals($payer));
    }

    public function test_the_same_run_made_twice_raises_one_invoice_and_orders_one_charge(): void
    {
        $payer = $this->payer();
        $today = $this->billingToday();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        $first = $this->bill($payer, $today);
        $second = $this->bill($payer, $today);

        $this->assertInstanceOf(BillingRun::class, $first);
        $this->assertInstanceOf(BillingRun::class, $second);
        $this->assertSame([$first->invoice->id, $first->charge?->id], [$second->invoice->id, $second->charge?->id]);
        $this->assertSame(BillingSchedule::originKey($payer, $today), $first->invoice->origin_key);
        $this->assertSame(BillingSchedule::originKey($payer, $today), $first->charge?->origin_key);
        $this->assertCount(1, $this->renewals($payer));
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(1, $this->jobsFor((string) $first->charge->public_id), 'The charge\'s job is pushed once.');
    }

    public function test_a_refused_price_leaves_no_invoice_no_charge_no_job_and_no_hook_and_says_why(): void
    {
        $payer = $this->payer();
        $today = $this->billingToday();
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->quotes->refuseWith(RefusalCode::PriceUnavailable);
        $hooks = DB::table('hook_outbox')->count();
        $waiting = $this->waiting();

        $run = $this->bill($payer, $today);

        $this->assertInstanceOf(Refusal::class, $run);
        $this->assertSame(RefusalCode::PriceUnavailable, $run->code);
        $this->assertCount(0, $this->renewals($payer));
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame([$hooks, $waiting], [DB::table('hook_outbox')->count(), $this->waiting()]);
        $this->assertSame([], $this->noticesQueued($membership->public_id));
        $this->assertSame(BillingRunOutcome::NotInvoiced->value, DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->value('outcome'));
    }

    public function test_a_membership_the_import_source_bills_and_one_assigned_without_charge_are_never_invoiced(): void
    {
        $payer = $this->payer();
        $today = $this->billingToday();
        $elsewhere = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->app->make(MembershipRepository::class)->changeBiller($elsewhere, MembershipBiller::ImportSource);
        $assigned = $this->fixture->assigned($this->people->person());
        $schedule = $this->app->make(BillingSchedule::class);

        $this->assertNotContains($payer->public_id, $schedule->payersDue($today, MembershipBiller::Here));
        $this->assertSame([], $schedule->itemsDue($payer->public_id, MembershipTermDays::after($today, 400), MembershipBiller::Here));
        $this->assertSame([], array_filter($schedule->itemsDue($this->app->make(MembershipDueItems::class)->payerOf($assigned)->public_id, MembershipTermDays::after($today, 400), MembershipBiller::Here), static fn (DueItem $item): bool => $item->forId === $assigned->public_id));
        $this->assertSame(RefusalCode::NothingOwed, $this->refusalOf($this->bill($payer, $today)));
        $this->assertCount(0, $this->renewals($payer));
        $this->assertContains($payer->public_id, $schedule->payersDue($today, MembershipBiller::ImportSource), 'Shadow billing asks what the source would charge.');
    }

    public function test_a_term_left_unpaid_is_not_invoiced_again_and_its_failure_opens_a_case(): void
    {
        $today = $this->billingToday();
        $this->onDay($today);
        $payer = $this->payer('neverWorks');
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);

        $this->onDay($due);
        $this->runHour();
        $this->onDay(MembershipTermDays::after($due, 1));
        $this->runHour();

        $this->assertCount(1, $this->renewals($payer), 'The unpaid term is not invoiced a second time.');
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $this->assertSame(PaymentsChargeState::Failed, $charge->state);
        $this->assertCount(1, $this->cases->opened);
        $opening = array_values($this->cases->opened)[0];
        $this->assertSame([InvoiceLineType::MembershipTerm, $membership->public_id, $payer->public_id, RecoveryCause::NeverWorks, $charge->public_id], [$opening->type, $opening->forId, $opening->payerPersonId, $opening->cause, $opening->failedChargeId]);
        $this->assertSame(BillingRunOutcome::LeftOut->value, DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->where('on_day', MembershipTermDays::after($due, 1))->value('outcome'));
    }

    public function test_a_failed_charge_of_dues_and_a_tote_opens_one_case_for_each_and_a_dropped_one_opens_none(): void
    {
        $today = $this->billingToday();
        $this->onDay($today);
        $totes = $this->totes();
        $payer = $this->payer('tryAgainLater');
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $totes->fallsDue($payer->public_id, $due, new DueItem(InvoiceLineType::ItemTerm, 'sampleTote', 'A tote, one month', new Money(700, self::CURRENCY)));

        $this->onDay($due);
        $this->runHour();

        $opened = array_map(static fn (OpenRecoveryCaseRequest $opening): array => [$opening->type, $opening->forId, $opening->cause, count($opening->lineIds)], array_values($this->cases->opened));
        $this->assertSame([[InvoiceLineType::MembershipTerm, $membership->public_id, RecoveryCause::TryAgainLater, 1], [InvoiceLineType::ItemTerm, 'sampleTote', RecoveryCause::TryAgainLater, 1]], $opened);

        $dropped = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $dropped->state = PaymentsChargeState::Dropped;
        $before = count($this->cases->opened);
        $this->app->make(RenewalCases::class)->told($dropped);
        $this->assertCount($before, $this->cases->opened, 'A dropped charge opens no case.');
    }

    public function test_a_payer_with_no_saved_method_is_invoiced_told_and_given_a_case_for_each_thing(): void
    {
        $payer = $this->payer(null);
        $today = $this->billingToday();
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        $run = $this->bill($payer, $today);

        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame([BillingRunOutcome::NoSavedMethod, null], [$run->outcome, $run->charge]);
        $this->assertSame([LedgerNotices::INVOICE_RAISED], $this->noticesQueued($run->invoice->public_id));
        $opening = array_values($this->cases->opened)[0];
        $this->assertSame([$membership->public_id, RecoveryCause::NoSavedMethod, null], [$opening->forId, $opening->cause, $opening->failedChargeId]);
    }

    public function test_a_membership_that_renews_by_invoice_is_invoiced_and_told_once_and_never_charged(): void
    {
        $payer = $this->payer();
        $today = $this->billingToday();
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->app->make(RenewalsByInvoice::class)->change($membership, true);

        $run = $this->bill($payer, $today);
        $this->bill($payer, $today);
        $this->bill($payer, MembershipTermDays::after($today, 1));

        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame([BillingRunOutcome::Invoiced, null], [$run->outcome, $run->charge]);
        $this->assertSame([LedgerNotices::INVOICE_RAISED], $this->noticesQueued($run->invoice->public_id), 'The invoice is told to its payer once.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertCount(1, $this->renewals($payer));
        $this->assertSame([], $this->cases->opened);
    }

    public function test_credit_is_spent_before_the_saved_method_is_charged(): void
    {
        $payer = $this->payer();
        $today = $this->billingToday();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, new Money(1000, self::CURRENCY), 'A sample credit.'));

        $run = $this->bill($payer, $today);

        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame([BillingRunOutcome::Charged, 1500], [$run->outcome, $run->charge?->amount], $run->words);
    }

    public function test_credit_that_covers_the_term_pays_it_in_full_and_charges_nothing(): void
    {
        $payer = $this->payer();
        $today = $this->billingToday();
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->ledger()->giveCredit($payer, new Money(5000, self::CURRENCY), 'A sample credit.');

        $run = $this->bill($payer, $today);

        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame([BillingRunOutcome::PaidInFull, null], [$run->outcome, $run->charge]);
        $this->assertSame(1, $this->hooksAbout('membership.renewed', 'membershipId', $membership->public_id), 'The term paid from credit is recorded in the same transaction.');
    }

    public function test_a_membership_a_legacy_subscription_pays_for_is_left_out_with_its_reason_whatever_method_is_saved(): void
    {
        $payer = $this->payer();
        $today = $this->billingToday();
        $this->onDay($today);
        $email = 'held-'.$this->ids->next()->value.'@example.org';
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(SignInAddressService::class)->changeOwnAddress($payer, $email)));
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->assertTrue($this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): true|Refusal => DB::transaction(fn (): true|Refusal => $this->app->make(SubscriptionReports::class)->record(
            $this->plugin,
            new SubscriptionReport(SubscriptionReportType::PaymentReceived, 'I-HELD-'.$this->ids->next()->value, CarbonImmutable::now()->toDateTimeImmutable(), 'PAY-HELD-'.$this->ids->next()->value, 'Completed', new Money(2500, self::CURRENCY), 1, $email),
        ))));
        $paidThrough = (string) $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
        $this->assertGreaterThan($today, $paidThrough, 'The subscription\'s payment paid the term that fell due today.');
        $this->onDay(MembershipTermDays::after($paidThrough, 1));

        $this->runHour();

        $this->assertCount(1, $this->renewals($payer), 'Only the term the subscription paid is invoiced; the next is left to the subscription.');
        $row = DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->first(['outcome', 'words']);
        $this->assertSame([BillingRunOutcome::LeftOut->value, 'Renewal is held: a subscription at the payment company still pays for it.'], [$row?->outcome, $row?->words]);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Its saved method is never charged.');
        $this->assertSame([RenewalHoldReason::LegacySubscription], $this->app->make(RenewalHolds::class)->heldFor($membership, MembershipTermDays::after($paidThrough, 1)));
    }

    #[Group('slow')]
    public function test_a_line_owed_here_holds_a_renewal_back_and_a_line_an_import_brought_never_does(): void
    {
        $payer = $this->payer();
        $today = $this->billingToday();
        $schedule = $this->app->make(BillingSchedule::class);
        $imported = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $brought = $this->actors->actingAs(self::importActor(), fn (): Invoice|Refusal => $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $imported->public_id, 'A term the source billed', new Money(2500, self::CURRENCY))),
        ], $today, originKey: 'sample-import:'.$this->ids->next()->value, raisedAt: CarbonImmutable::now()->subDays(40)->toDateTimeImmutable())));
        $this->assertInstanceOf(Invoice::class, $brought);
        $this->assertContains($payer->public_id, $schedule->payersDue($today, MembershipBiller::Here), 'A line an import brought never holds a renewal back.');

        $other = $this->payer();
        $held = $this->paidMembership($other, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->ledgerRows->invoice($other, [900], InvoiceLineType::MembershipTerm, forId: $held->public_id);
        $this->assertNotContains($other->public_id, $schedule->payersDue($today, MembershipBiller::Here), 'A line raised here and still owed holds it back.');
    }

    /**
     * The code of a refusal, failing where the answer is not one.
     *
     * @param  BillingRun|Refusal  $result  The answer.
     */
    private function refusalOf(BillingRun|Refusal $result): RefusalCode
    {
        $this->assertInstanceOf(Refusal::class, $result);

        return $result->code;
    }
}
