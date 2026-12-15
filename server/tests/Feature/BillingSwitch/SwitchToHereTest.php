<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\NamedLock;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Models\Billing\AccountBillingDay;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Imports\ImportRuns;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Services\Memberships\PlanService;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;

/**
 * Switching a membership the import source bills to this system (docs/design.md MIG-14, MIG-7, PAY-33),
 * with the clock stopped: it is billed here from the day after the last day the source was paid through
 * and never before, a day already passed is billed by the next run, and a short month keeps the day the
 * source billed on. Each refusal of the one decider stops it, with its words, and nothing is written; a
 * payer with no card is switched where the membership renews by invoice, a legacy subscription holds it,
 * or a reason is given. A household's membership is switched once, on its payer's card. Setting the biller
 * it has writes nothing, and a repeat under the same idempotency key answers the first.
 */
final class SwitchToHereTest extends BillingSwitchTestCase
{
    /**
     * The source's span runs from 26 days before a 15th to 4 days after it. After a month of 30 days it is a
     * month and a day, so the billing day is counted from the day after it; after a month of 31 days it is
     * exactly a month, so the billing day is counted from the span's first day, the same day of the month
     * (BillingDays::mirrorDay()). Either way the first term here starts the day after the paid-through day.
     *
     * @return array<string, array{0: int}>
     */
    public static function monthsBefore(): array
    {
        return ['after a month of 30 days' => [30], 'after a month of 31 days, the span exactly a month' => [31]];
    }

    #[DataProvider('monthsBefore')]
    public function test_a_switched_membership_is_charged_from_the_day_after_the_source_s_paid_through_day_and_never_before(int $daysInMonthBefore): void
    {
        $today = $this->next15thAfterAMonthOf($daysInMonthBefore);
        $payer = $this->payer();
        $startsOn = MembershipTermDays::after($today, -26);
        $membership = $this->fromSource($payer, $startsOn, MembershipTermDays::after($today, 4));

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('billedBy', 'here')->assertJsonPath('switchedOn', $today)->assertJsonPath('ready', false)->assertJsonPath('notReadyReasons', []);

        $this->assertSame([MembershipBiller::Here, $today, null], [$this->reread($membership)->billed_by, $this->reread($membership)->biller_since, $this->reread($membership)->biller_reason]);
        $this->assertSame($daysInMonthBefore === 31 ? $startsOn : MembershipTermDays::after($today, 5), $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->sole()->counted_from, 'The billing day is the day after the source\'s paid-through day, counted from the span\'s first day where that is the same day of the month.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged at the switch.');
        for ($day = $today; $day <= MembershipTermDays::after($today, 4); $day = MembershipTermDays::after($day, 1)) {
            $this->onDay($day);
            $this->runSchedule();
            $this->assertSame([], $this->renewals($payer), "Nothing is billed on {$day}, a day paid at the source.");
        }
        $this->onDay(MembershipTermDays::after($today, 5));
        $this->runSchedule();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals);
        $this->assertSame([MembershipTermDays::after($today, 5), 2500], $this->termOf($renewals[0], $membership));
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Its card is charged once.');
    }

    public function test_a_day_already_passed_is_billed_by_the_next_run(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore(MembershipTermDays::after($today, -3)), MembershipTermDays::after($today, -4));

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->runSchedule();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals, 'The term that fell due three days ago is billed by the next run.');
        $this->assertSame([MembershipTermDays::after($today, -3), 2500], $this->termOf($renewals[0], $membership));
    }

    public function test_a_membership_switched_in_a_short_month_keeps_the_day_the_source_billed_on(): void
    {
        $year = (int) CarbonImmutable::now()->addYear()->format('Y');
        while (CarbonImmutable::parse($year.'-01-01')->isLeapYear()) {
            $year++;
        }
        $february28 = sprintf('%04d-02-28', $year);
        $this->onDay($february28);
        $payer = $this->payer();
        $membership = $this->fromSource($payer, sprintf('%04d-01-31', $year), sprintf('%04d-02-27', $year));

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->runSchedule();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals);
        $this->assertSame([$february28, 2500], $this->termOf($renewals[0], $membership), 'The source charged on the 28th, the last day of February, and so is the first term here.');
        $this->assertSame(sprintf('%04d-03-30', $year), $this->lineOf($renewals[0], $membership)->term_ends_on, 'And March is back on the 31st.');
    }

    public function test_a_stale_record_is_refused_until_it_is_refreshed(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1), refreshed: false);

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(409)->assertJsonPath('error.code', 'sourceRecordStale')
            ->assertJsonPath('error.message', 'You can\'t switch this membership until it has been refreshed from the source in the last 15 minutes.');
        $this->refresh($payer);
        $this->travel(16)->minutes();
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(409)->assertJsonPath('error.code', 'sourceRecordStale');
        $this->assertNothingSwitched($membership);

        $this->refresh($payer);
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
    }

    public function test_a_run_of_the_source_under_way_is_refused(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->asImport(fn (): mixed => $this->app->make(ImportRuns::class)->start($this->source, false, null, null));

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(409)->assertJsonPath('error.code', 'runInProgress')
            ->assertJsonPath('error.message', 'You can\'t switch this membership while an import from the source is running. Try again when it is done.');
        $this->assertNothingSwitched($membership);
    }

    public function test_a_source_that_still_renews_or_says_nothing_is_refused(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $words = 'You can\'t switch this membership while the source still renews it automatically. Stop the automatic renewal there, then refresh it.';
        foreach ([true, null] as $renews) {
            $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1), $renews);

            $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(422)->assertJsonPath('error.code', 'sourceStillRenews')->assertJsonPath('error.message', $words);
            $this->assertNothingSwitched($membership);
        }
        $this->sourceNowSays($membership, MembershipTermDays::after($today, -1), false);
        $this->refresh($payer);
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
    }

    public function test_a_payer_with_no_card_is_refused_without_a_reason_and_switched_with_one(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer(null);
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod')
            ->assertJsonPath('error.message', 'You can\'t switch this membership until the payer saves a card here, or you give a reason.');
        $this->switchAsAdmin($membership, MembershipBiller::Here, '   ')->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertNothingSwitched($membership);

        $this->switchAsAdmin($membership, MembershipBiller::Here, 'Last group: told by phone, will pay the invoice.')->assertStatus(200)
            ->assertJsonPath('billerReason', 'Last group: told by phone, will pay the invoice.')->assertJsonPath('savedMethod', false);
        $this->assertSame('Last group: told by phone, will pay the invoice.', $this->reread($membership)->biller_reason);
    }

    public function test_a_payer_with_no_card_is_switched_where_it_renews_by_invoice_or_a_legacy_subscription_holds_it(): void
    {
        $today = $this->billingToday();
        $byInvoice = $this->fromSource($this->payer(null), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->app->make(RenewalsByInvoice::class)->change($byInvoice, true);
        $legacyPayer = $this->payer(null);
        $legacy = $this->fromSource($legacyPayer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(function () use ($legacyPayer, $legacy): mixed {
            $this->assertTrue($this->app->make(NamedLock::class)->acquireForTransaction(LegacySubscriptions::personLock($legacyPayer->id), 0));

            return $this->app->make(LegacySubscriptions::class)->recordFromImport($this->plugin->recordId ?? 0, $legacyPayer, $legacy, 'sub-'.$this->ids->next()->value, null);
        }));

        $this->switchAsAdmin($byInvoice, MembershipBiller::Here)->assertStatus(200)->assertJsonPath('renewsByInvoice', true);
        $this->switchAsAdmin($legacy, MembershipBiller::Here)->assertStatus(200);

        $this->assertSame([MembershipBiller::Here, MembershipBiller::Here], [$this->reread($byInvoice)->billed_by, $this->reread($legacy)->billed_by]);
        $this->runSchedule();
        $this->assertSame(0, $this->stored(Charge::class)->whereIn('person_id', [$legacyPayer->id])->count(), 'The legacy subscription still pays; nothing is charged here.');
    }

    public function test_a_membership_with_no_paid_through_day_is_refused(): void
    {
        $this->billingToday();
        $membership = $this->fromSource($this->payer(), $this->today(), null);

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.membership', 'You can\'t switch this membership until the source gives the last day it is paid through. Set it there, then refresh it.');
        $this->assertNothingSwitched($membership);
    }

    public function test_a_households_membership_is_switched_once_and_charged_to_its_payers_card(): void
    {
        $today = $this->billingToday();
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->people->household();
        $this->savedFake($payer, $this->plugin);
        $plan = $this->householdPlan();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1), plan: $plan, household: $household);

        $first = $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200)->assertJsonPath('payer.id', $payer->public_id)->assertJsonPath('savedMethod', true);
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200)->assertJsonPath('switchedOn', $first->json('switchedOn'));
        $this->bill($payer, $today);
        $this->work();

        $this->assertCount(1, $this->renewals($payer), 'One invoice, to the household\'s payer.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $adult->id)->count());
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('household_id', $household->id)->count(), 'One billing day, the household\'s.');
    }

    public function test_setting_the_biller_it_has_writes_nothing_and_a_repeat_answers_the_first(): void
    {
        $today = $this->billingToday();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        [, $as] = $this->signedIn(self::SWITCHES);
        $entries = DB::table('audit_entries')->where('record_public_id', $membership->public_id)->count();

        $this->switchTo($membership, MembershipBiller::ImportSource, $as)->assertStatus(200)->assertJsonPath('billedBy', 'importSource');
        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $membership->public_id)->count(), 'Nothing is written.');

        $headers = [...$as, 'Idempotency-Key' => 'switch-once-'.$this->ids->next()->value];
        $first = $this->switchTo($membership, MembershipBiller::Here, $headers)->assertStatus(200);
        $this->assertSame($first->json(), $this->switchTo($membership, MembershipBiller::Here, $headers)->assertStatus(200)->json(), 'The repeat answers the first.');
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count(), 'The day is written once.');
    }

    /**
     * Assert a membership is still billed by the source, with no billing day and no reason.
     *
     * @param  Membership  $membership  The membership.
     */
    private function assertNothingSwitched(Membership $membership): void
    {
        $stored = $this->reread($membership);
        $this->assertSame([MembershipBiller::ImportSource, null], [$stored->billed_by, $stored->biller_reason]);
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count(), 'No billing day is written.');
    }

    /**
     * The first day and the amount of a membership's term on an invoice.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  Membership  $membership  The membership.
     * @return array{0: ?string, 1: int}
     */
    private function termOf(Invoice $invoice, Membership $membership): array
    {
        $line = $this->lineOf($invoice, $membership);

        return [$line->term_starts_on, $line->amount];
    }

    /**
     * A membership's term on an invoice.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  Membership  $membership  The membership.
     */
    private function lineOf(Invoice $invoice, Membership $membership): InvoiceLine
    {
        return $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)->sole();
    }

    /**
     * A plan for a household of up to four.
     */
    private function householdPlan(): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Family Plan '.$this->ids->next()->value,
            price: new Money(4000, self::CURRENCY),
            term: PlanTerm::Monthly,
            peopleCovered: 4,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * Move the clock to the next 15th of a month whose month before has some number of days, at the hour
     * the tests bill at, and answer it.
     *
     * @param  int  $days  How many days the month before has: 30 or 31.
     */
    private function next15thAfterAMonthOf(int $days): string
    {
        $day = CarbonImmutable::now()->addDay();
        while ((int) $day->format('d') !== 15 || (int) $day->subMonthNoOverflow()->format('t') !== $days) {
            $day = $day->addDay();
        }
        $this->onDay($day->format('Y-m-d'));

        return $day->format('Y-m-d');
    }
}
