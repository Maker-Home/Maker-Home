<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Jobs\Billing\SendBillingNotice;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Pricing\TaxClass;
use App\Services\Billing\BillingAccounts;
use App\Services\Billing\BillingNotices;
use App\Services\Billing\ComingCharges;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\FreeMonthCounts;
use App\Services\Memberships\FreeMonthService;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanService;
use App\Services\Pricing\TaxTable;
use App\Services\Reports\Money\AccountingExportReport;
use App\Services\Reports\Money\IncomeByTypeReport;
use App\Services\Reports\Money\SalesTaxReport;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Billing\BillingRun;
use App\Support\Billing\BillingSettings;
use App\Support\Billing\ExpectedRenewal;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChangePreview;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * A renewal a free month covers (docs/design.md PAY-73, PAY-5, PAY-7, PAY-33, PAY-43, PAY-68, P6, P7), on
 * the real price quote: a monthly renewal with a month left is raised with its dues taken off whole by a
 * change that names the month's reason, taxed nothing, paid in full as raised and its span recorded, with no
 * charge, no payment row and nothing asked of the payment company; anything else due that day is charged as
 * usual; each month left covers one renewal, the oldest grant's first, and the one after is charged; a
 * household's membership is covered whole, and a payer's other membership is not; a yearly member's month is
 * one month at nothing, and the year is billed a month later at its price on the same day of the month; the
 * next charge, the renewals expected and the yearly notice say so before and after; a plan change keeps the
 * months, and a change asked in a term a free month covers, the yearly member's month among them, waits for
 * that term's end and charges, owes, credits and refunds nothing, is removed by the member who asked it with
 * the membership as it was, and the yearly member's is billed once at the new plan's year; a cancel or an end uses none; a run made
 * twice uses one month; and the money reports read the same before and after. Payments, so each protection has
 * its test. The types of line a test puts in a class, and the notices of the grants it gives, are put back.
 */
final class FreeMonthRenewalTest extends BillingTestCase
{
    /** The reason of the first grant. */
    private const string REASON = 'Thank you for running the open house.';

    /** The reason of a second grant. */
    private const string LATER_REASON = 'Thank you for teaching the welding class.';

    private PricingFixture $pricing;

    /** @var array<string, ?TaxClass> The class of each type of line before the test, by the type's value. */
    private array $typeClasses = [];

    /** @var list<string> The public ids of the grants this test gave, whose notices it takes off the queue. */
    private array $grants = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PriceQuotes::class);
        $this->app->forgetInstance(PricingFixture::class);
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->typeClasses = $this->app->make(TaxTable::class)->typeClasses();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->grants as $grantId) {
            DB::table('jobs')->where('payload', 'like', '%SendFreeMonthsNotice%')->where('payload', 'like', '%'.$grantId.'%')->delete();
        }
        $table = $this->app->make(TaxTable::class);
        foreach ([InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm] as $type) {
            $class = $this->typeClasses[$type->value] ?? null;
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, $class, $class?->taxed === true ? PricingFixture::ADVICE : null));
        }
        parent::tearDown();
    }

    public function test_a_monthly_renewal_with_a_month_left_is_invoiced_at_nothing_paid_in_full_and_charged_nothing(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($membership, 1, self::REASON);
        $due = $billingDay->monthsAfter($today, 1);
        $asked = count($this->provider->charges);
        $payments = $this->stored(Payment::class)->where('payer_person_id', $payer->id)->count();

        $this->onDay($due);
        $this->runHour();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals);
        $line = $this->linesOf($renewals[0])[0];
        $this->assertSame([InvoiceLineType::MembershipTerm, $due, MembershipTermDays::lastOf($billingDay, $due), 0], [$line->type, $line->term_starts_on, $line->term_ends_on, $line->amount]);
        $this->assertSame([[-2500, 'Free month: '.self::REASON, FreeMonthService::RULE]], $this->changesOf($line));
        $this->assertSame(0, $this->reader()->view($renewals[0])->owed(), 'Nothing is owed.');
        $this->assertSame(BillingRunOutcome::PaidInFull->value, DB::table('billing_run_rows')->where('payer_person_id', $payer->id)->where('on_day', $due)->value('outcome'));
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'No charge is ordered.');
        $this->assertSame($asked, count($this->provider->charges), 'The payment company is asked nothing.');
        $this->assertSame($payments, $this->stored(Payment::class)->where('payer_person_id', $payer->id)->count(), 'No payment row is made.');
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count(), 'No credit is made.');
        $this->assertSame(MembershipTermDays::lastOf($billingDay, $due), $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$membership])[$membership->id]->paidThrough(), 'The span is recorded.');
        $this->assertSame(1, $this->hooksAbout('membership.renewed', 'membershipId', $membership->public_id), 'The membership renews.');
        $this->assertSame(0, $this->left($membership));
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%'.$renewals[0]->public_id.'%')->where('payload', 'like', '%SendLedgerNotice%')->count(), 'An invoice of nothing sends no mail.');

        $next = $billingDay->monthsAfter($due, 1);
        $this->onDay($next);
        $this->runHour();
        $this->assertCount(2, $this->renewals($payer));
        $this->assertSame([2500, $next], [$this->stored(Charge::class)->where('person_id', $payer->id)->sole()->amount, $this->linesOf($this->renewals($payer)[1])[0]->term_starts_on], 'The renewal after it is charged its price, on the same billing day.');
    }

    public function test_two_months_cover_two_renewals_the_oldest_grants_first_and_the_third_is_charged(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($membership, 1, self::REASON);
        $this->giveFreeMonths($membership, 1, self::LATER_REASON);

        foreach ([1, 2, 3] as $month) {
            $this->bill($payer, $billingDay->monthsAfter($today, $month));
        }

        $lines = array_map(fn (Invoice $invoice): InvoiceLine => $this->linesOf($invoice)[0], $this->renewals($payer));
        $this->assertSame([0, 0, 2500], array_map(static fn (InvoiceLine $line): int => $line->amount, $lines));
        $this->assertSame([[[-2500, 'Free month: '.self::REASON, FreeMonthService::RULE]], [[-2500, 'Free month: '.self::LATER_REASON, FreeMonthService::RULE]], []], array_map($this->changesOf(...), $lines));
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->left($membership));
    }

    public function test_a_tote_due_the_same_day_is_charged_alone_and_taxed_while_the_free_line_is_taxed_nothing(): void
    {
        $this->pricing->taxClass(['Sales tax' => 60000], [InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm]);
        $today = $this->billingToday();
        $totes = $this->totes();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($membership, 1, self::REASON);
        $due = $billingDay->monthsAfter($today, 1);
        $totes->fallsDue($payer->public_id, $due, new DueItem(InvoiceLineType::ItemTerm, 'sampleTote', 'A tote, one month', new Money(700, self::CURRENCY), new LineTerm($due, MembershipTermDays::lastOf($billingDay, $due))));

        $run = $this->bill($payer, $due);

        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame(BillingRunOutcome::Charged, $run->outcome);
        [$dues, $tote] = $this->linesOf($run->invoice);
        $this->assertSame([0, 0], [$dues->amount, (int) $this->stored(InvoiceLineTax::class)->where('invoice_line_id', $dues->id)->sum('amount')], 'The free line and its tax stand at nothing.');
        $this->assertSame([700, 42], [$tote->amount, (int) $this->stored(InvoiceLineTax::class)->where('invoice_line_id', $tote->id)->sum('amount')]);
        $this->assertSame(742, $this->stored(Charge::class)->where('person_id', $payer->id)->sole()->amount, 'Only the tote and its tax are charged.');
        $this->assertSame(0, $this->left($membership));
    }

    public function test_a_households_membership_is_covered_whole_and_a_payers_other_membership_is_charged(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        ['household' => $household, 'payer' => $payer] = $this->people->household();
        $this->savedFake($payer, $this->plugin);
        $family = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $this->familyPlan(), household: $household));
        $this->assertInstanceOf(Membership::class, $family);
        $this->firstTerm($payer, $family, $today, MembershipTermDays::lastOf($billingDay, $today), 6000);
        $other = $this->payer();
        $given = $this->paidMembership($other, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $notGiven = $this->paidMembership($other, $this->planOf(PlanTerm::Monthly, 1800), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($family, 1, self::REASON);
        $this->giveFreeMonths($given, 1, self::REASON);
        $due = $billingDay->monthsAfter($today, 1);

        $covered = $this->bill($payer, $due);
        $both = $this->bill($other, $due);

        $this->assertInstanceOf(BillingRun::class, $covered);
        $this->assertSame([BillingRunOutcome::PaidInFull, [0]], [$covered->outcome, array_map(static fn (InvoiceLine $line): int => $line->amount, $this->linesOf($covered->invoice))], 'One price covers the household, and one month covers it.');
        $this->assertInstanceOf(BillingRun::class, $both);
        $amounts = [];
        foreach ($this->linesOf($both->invoice) as $line) {
            $amounts[$line->for_record] = $line->amount;
        }
        $this->assertSame([$given->public_id => 0, $notGiven->public_id => 1800], $amounts, 'A grant covers only its own membership\'s line.');
        $this->assertSame(1800, $both->charge?->amount);
        $this->assertSame([0, 0, 0], [$this->left($family), $this->left($given), $this->left($notGiven)]);
    }

    public function test_a_yearly_member_renews_a_month_free_and_is_billed_the_year_a_month_later_on_the_same_day_at_its_price(): void
    {
        $due = $this->billingToday();
        $billingDay = new BillingDay($due);
        $payer = $this->payer();
        $plan = $this->planOf(PlanTerm::Yearly, 30000);
        $membership = $this->paidMembership($payer, $plan, MembershipTermDays::monthBefore($due), MembershipTermDays::before($due));
        $this->giveFreeMonths($membership, 2, self::REASON);
        $first = $billingDay->monthsAfter($due, 1);
        $second = $billingDay->monthsAfter($due, 2);

        $this->bill($payer, $due);
        $this->bill($payer, $first);
        $this->bill($payer, $second);

        $lines = array_map(fn (Invoice $invoice): InvoiceLine => $this->linesOf($invoice)[0], $this->renewals($payer));
        $monthOf = static fn (string $from): int => Proration::partTermThrough(new Term($billingDay, PlanTerm::Yearly, $from), $from, MembershipTermDays::lastOf($billingDay, $from), $plan->price())->amount->amount;
        $this->assertSame([
            [$due, MembershipTermDays::lastOf($billingDay, $due), 0, [[-$monthOf($due), 'Free month: '.self::REASON, FreeMonthService::RULE]]],
            [$first, MembershipTermDays::lastOf($billingDay, $first), 0, [[-$monthOf($first), 'Free month: '.self::REASON, FreeMonthService::RULE]]],
            [$second, MembershipTermDays::lastOfYear($billingDay, $second), 30000, []],
        ], array_map(fn (InvoiceLine $line): array => [$line->term_starts_on, $line->term_ends_on, $line->amount, $this->changesOf($line)], $lines), 'Each month left is one month at nothing; the year follows at its price, on the same day of the month.');
        $this->assertSame([30000], array_map(static fn (Charge $charge): int => $charge->amount, $this->stored(Charge::class)->where('person_id', $payer->id)->get()->all()));
        $this->assertSame(0, $this->left($membership));
    }

    public function test_the_next_charge_the_renewals_expected_and_the_account_say_the_free_month_and_the_pushed_charge(): void
    {
        $due = MembershipTermDays::after($this->billingToday(), 3);
        $billingDay = new BillingDay($due);
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), MembershipTermDays::monthBefore($due), MembershipTermDays::before($due));
        $pushed = $billingDay->monthsAfter($due, 1);
        [, $own] = $this->signedIn(person: $payer);
        [, $admin] = $this->signedIn([Permission::MoneyBillingRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);
        $today = $this->app->make(MembershipDays::class)->today();
        $until = MembershipTermDays::after($today, 45);

        $before = $this->account($payer, $own);
        $this->assertSame([$due, $due], [$before['things'][0]['nextDueOn'], $before['things'][0]['nextChargedOn']]);
        $this->assertSame([[30000, false]], array_map(static fn (array $item): array => [$item['listTotal']['amount'], $item['things'][0]['freeMonth']], $this->expected($admin, $membership, $today, $until)));
        $this->giveFreeMonths($membership, 1, self::REASON);

        $account = $this->account($payer, $own);
        $this->assertSame([$due, $pushed], [$account['things'][0]['nextDueOn'], $account['things'][0]['nextChargedOn']], 'The next charge of its price is a month later.');
        $charge = $account['nextCharge'];
        $this->assertIsArray($charge);
        $this->assertSame([$due, 0], [$charge['dueOn'], $charge['total']['amount']]);
        $this->assertSame(0, $charge['lines'][0]['beforeTax']['amount']);
        $this->assertSame([['reason' => 'Free month: '.self::REASON, 'rule' => FreeMonthService::RULE]], array_map(static fn (array $change): array => ['reason' => $change['reason'], 'rule' => $change['rule']], $charge['lines'][0]['priceChanges']));
        $this->assertLessThan(0, $charge['lines'][0]['priceChanges'][0]['amount']['amount']);
        $this->assertSame(
            [[$due, 0, true, MembershipTermDays::lastOf($billingDay, $due)], [$pushed, 30000, false, MembershipTermDays::lastOfYear($billingDay, $pushed)]],
            array_map(static fn (array $item): array => [$item['dueOn'], $item['listTotal']['amount'], $item['things'][0]['freeMonth'], $item['things'][0]['termEndsOn']], $this->expected($admin, $membership, $today, $until)),
            'The free month is listed, marked and left out of the total, and the year is listed on the day it is charged at its price.',
        );
        $report = array_values(array_filter($this->app->make(BillingAccounts::class)->expectedRenewals($today, $until), static fn (ExpectedRenewal $renewal): bool => $renewal->payerId === $payer->public_id));
        $this->assertSame([0, 30000], array_map(static fn (ExpectedRenewal $renewal): int => $renewal->listTotal->amount, $report), 'The report of renewals expected reads the same.');

        $this->bill($payer, $due);
        $after = $this->account($payer, $own);
        $this->assertSame([$pushed, $pushed], [$after['things'][0]['nextDueOn'], $after['things'][0]['nextChargedOn']]);
        $this->assertSame([[$pushed, 30000, false]], array_map(static fn (array $item): array => [$item['dueOn'], $item['listTotal']['amount'], $item['things'][0]['freeMonth']], $this->expected($admin, $membership, $today, $until)));
    }

    public function test_the_yearly_notice_goes_before_the_pushed_charge_at_its_price_and_a_payer_without_a_method_is_told_of_the_charged_one(): void
    {
        $due = MembershipTermDays::after($this->billingToday(), 3);
        $billingDay = new BillingDay($due);
        $pushed = $billingDay->monthsAfter($due, 1);
        $this->settings->set(BillingSettings::YEARLY_RENEWAL_NOTICE_DAYS, 45);
        $this->settings->set(BillingSettings::CARD_EXPIRY_NOTICE_DAYS, 45);
        $payer = $this->payer();
        $yearly = $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), MembershipTermDays::monthBefore($due), MembershipTermDays::before($due));
        $this->giveFreeMonths($yearly, 1, self::REASON);
        $withoutMethod = $this->payer(null);
        $monthly = $this->paidMembership($withoutMethod, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::before($due));
        $this->giveFreeMonths($monthly, 1, self::REASON);

        $this->actors->actingAs(FakeActorContext::job('scheduledJob:billing.announceComingCharges'), fn (): array => $this->app->make(ComingCharges::class)->announce());

        $this->assertSame([[BillingNotices::RENEWAL_COMING, $yearly->public_id, $pushed]], $this->noticesFor([$yearly->public_id]), 'The free month is told of to nobody; the year is told of before its day.');
        $this->assertSame([[BillingNotices::NO_SAVED_METHOD, $withoutMethod->public_id, $pushed]], $this->noticesFor([$withoutMethod->public_id]), 'A missing method is told of before the renewal that would be charged.');
        foreach (DB::table('jobs')->where('payload', 'like', '%SendBillingNotice%')->where('payload', 'like', '%'.$yearly->public_id.'%')->get(['id', 'payload']) as $row) {
            DB::table('jobs')->where('id', $row->id)->delete();
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendBillingNotice::class]]);
            $this->assertInstanceOf(SendBillingNotice::class, $command);
            $command->handle($this->app->make(BillingNotices::class));
        }
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === BillingNotices::RENEWAL_COMING && ($one['target']->parameters['subjectId'] ?? null) === $yearly->public_id));
        $this->assertCount(1, $sent);
        $this->assertSame(['$300.00', $pushed], [$sent[0]['target']->parameters['amount'], $sent[0]['target']->parameters['renewsOn']]);
        DB::table('jobs')->where('payload', 'like', '%SendBillingNotice%')->where('payload', 'like', '%'.$withoutMethod->public_id.'%')->delete();
    }

    public function test_a_move_down_asked_at_once_in_a_free_month_waits_for_its_end_charges_and_credits_nothing_and_keeps_the_months(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($membership, 2, self::REASON);
        $due = $billingDay->monthsAfter($today, 1);
        $next = $billingDay->monthsAfter($due, 1);
        $this->bill($payer, $due);
        $this->onDay(MembershipTermDays::after($due, 10));

        $change = $this->changeInFreeMonth($membership, $this->planOf(PlanTerm::Monthly, 1800), PlanChangeTimeframe::Now, $next);

        $this->assertNothingMovedFor($payer, $change, $next);
        $this->assertSame(1, $this->left($membership), 'The month left stays.');
        $run = $this->bill($payer, $next);
        $this->assertInstanceOf(BillingRun::class, $run);
        $line = $this->linesOf($run->invoice)[0];
        $this->assertSame([0, [[-1800, 'Free month: '.self::REASON, FreeMonthService::RULE]]], [$line->amount, $this->changesOf($line)], 'The month left covers the next renewal at the new plan.');
        $this->assertSame(0, $this->left($membership));
    }

    public function test_a_move_up_asked_at_once_in_a_free_month_waits_for_its_end_and_charges_nothing_until_the_renewal(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($membership, 1, self::REASON);
        $due = $billingDay->monthsAfter($today, 1);
        $next = $billingDay->monthsAfter($due, 1);
        $this->bill($payer, $due);
        $this->onDay(MembershipTermDays::after($due, 10));

        $change = $this->changeInFreeMonth($membership, $this->planOf(PlanTerm::Monthly, 4000), null, $next);

        $this->assertNothingMovedFor($payer, $change, $next);
        $run = $this->bill($payer, $next);
        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame([4000, 4000], [$this->linesOf($run->invoice)[0]->amount, $run->charge?->amount], 'The renewal after the free month is charged at the new plan.');
    }

    public function test_a_move_up_the_member_asks_in_a_free_month_is_removed_by_the_member_and_the_membership_is_as_it_was(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $plan = $this->planOf();
        $membership = $this->paidMembership($payer, $plan, $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($membership, 2, self::REASON);
        $due = $billingDay->monthsAfter($today, 1);
        $next = $billingDay->monthsAfter($due, 1);
        $this->bill($payer, $due);
        $this->onDay(MembershipTermDays::after($due, 10));
        [, $as] = $this->signedIn(person: $payer);
        $path = '/api/v1/memberships/'.$membership->public_id;
        $bigger = $this->planOf(PlanTerm::Monthly, 4000);
        $body = ShownPlanChange::body($this->app->make(MembershipPlanChanges::class), $membership, ['planId' => $bigger->public_id, 'effectiveOn' => $next]);
        $asked = $this->callOperationFromRead('POST', $path.'/planChanges', $body, $as);
        $asked->assertStatus(202)->assertJsonPath('state', 'scheduled')->assertJsonPath('effectiveOn', $next);

        $this->callOperationFromRead('DELETE', $path.'/planChanges/'.$asked->json('id'), null, $as)->assertStatus(200)
            ->assertJsonPath('plan.id', $plan->public_id)->assertJsonPath('pendingPlanChange', null)->assertJsonPath('freeMonthsLeft', 1);

        $change = $this->stored(MembershipPlanChange::class)->where('public_id', $asked->json('id'))->sole();
        $this->assertSame(PlanChangeState::Removed, $change->state);
        $this->assertNothingMovedFor($payer, $change, $next, PlanChangeState::Removed);
        $this->assertSame(1, $this->left($membership), 'The month left stays.');
        $preview = $this->callOperationFromRead('POST', $path.'/planChanges/preview', ['planId' => $bigger->public_id], $as)->assertStatus(200);
        $this->assertSame(['termEnd', $next, $next, null, [], 0, 0, 0], [$preview->json('takesEffect'), $preview->json('effectiveOn'), $preview->json('atTermEnd'), $preview->json('now'), $preview->json('price.lines'), $preview->json('price.total.amount'), $preview->json('creditApplied.amount'), $preview->json('amountDue.amount')], 'The preview says when the change takes effect, with no line and nothing due.');
        $run = $this->bill($payer, $next);
        $this->assertInstanceOf(BillingRun::class, $run);
        $line = $this->linesOf($run->invoice)[0];
        $this->assertSame([0, [[-2500, 'Free month: '.self::REASON, FreeMonthService::RULE]]], [$line->amount, $this->changesOf($line)], 'The month left covers the next renewal at the plan it was on.');
    }

    public function test_a_yearly_members_month_at_nothing_is_a_free_term_and_a_change_waits_for_its_end_and_is_billed_once_at_the_new_yearly_price(): void
    {
        $due = $this->billingToday();
        $billingDay = new BillingDay($due);
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), MembershipTermDays::monthBefore($due), MembershipTermDays::before($due));
        $this->giveFreeMonths($membership, 1, self::REASON);
        $this->bill($payer, $due);
        $this->onDay(MembershipTermDays::after($due, 10));

        $after = $billingDay->monthsAfter($due, 1);
        $change = $this->changeInFreeMonth($membership, $this->planOf(PlanTerm::Yearly, 36000), null, $after);

        $this->assertNothingMovedFor($payer, $change, $after);
        $run = $this->bill($payer, $after);
        $again = $this->bill($payer, $after);
        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertInstanceOf(BillingRun::class, $again);
        $line = $this->linesOf($run->invoice)[0];
        $this->assertSame([$after, MembershipTermDays::lastOfYear($billingDay, $after), 36000, []], [$line->term_starts_on, $line->term_ends_on, $line->amount, $this->changesOf($line)], 'The renewal after the month at nothing is the new plan\'s year at its price.');
        $this->assertSame([36000], array_map(static fn (Charge $charge): int => $charge->amount, $this->stored(Charge::class)->where('person_id', $payer->id)->get()->all()), 'It is charged once.');
    }

    public function test_a_cancel_or_an_end_uses_no_month(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $admin = $this->people->person();
        $memberships = $this->app->make(MembershipRepository::class);
        $canceledPayer = $this->payer();
        $canceled = $this->paidMembership($canceledPayer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $endedPayer = $this->payer();
        $ended = $this->paidMembership($endedPayer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($canceled, 1, self::REASON);
        $this->giveFreeMonths($ended, 1, self::REASON);
        $this->assertNotInstanceOf(Refusal::class, $memberships->cancel($canceled, ActedBy::person($admin)));
        $this->assertNotInstanceOf(Refusal::class, $memberships->end($ended, MembershipTermDays::lastOf($billingDay, $today), 'Moved away.', ActedBy::person($admin)));
        $due = $billingDay->monthsAfter($today, 1);

        foreach ([$canceledPayer, $endedPayer] as $payer) {
            $run = $this->bill($payer, $due);
            $this->assertInstanceOf(Refusal::class, $run);
            $this->assertSame(RefusalCode::NothingOwed, $run->code);
        }

        $this->assertSame([1, 1], [$this->left($canceled), $this->left($ended)], 'Nothing renews, so nothing is used.');
    }

    public function test_a_run_made_twice_for_one_day_uses_one_month(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($membership, 2, self::REASON);
        $due = $billingDay->monthsAfter($today, 1);

        $first = $this->bill($payer, $due);
        $again = $this->bill($payer, $due);
        $this->onDay(MembershipTermDays::after($due, 1));
        $later = $this->bill($payer, MembershipTermDays::after($due, 1));

        $this->assertInstanceOf(BillingRun::class, $first);
        $this->assertInstanceOf(BillingRun::class, $again);
        $this->assertSame($first->invoice->public_id, $again->invoice->public_id);
        $this->assertInstanceOf(Refusal::class, $later, 'A term invoiced is due no more.');
        $this->assertCount(1, $this->renewals($payer));
        $this->assertSame(1, $this->left($membership));
    }

    public function test_the_money_reports_read_the_same_before_and_after_a_free_renewal(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->giveFreeMonths($membership, 1, self::REASON);
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $before = $this->moneyReports($due);

        $this->bill($payer, $due);

        $this->assertCount(1, $this->renewals($payer));
        $this->assertSame($before, $this->moneyReports($due), 'A free month moves no money, so it is no income, no tax and no refund.');
    }

    /**
     * Give a membership free months, as an admin who holds no membership of it.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $months  How many.
     * @param  string  $reason  Why.
     */
    private function giveFreeMonths(Membership $membership, int $months, string $reason): FreeMonthGrant
    {
        $grant = $this->app->make(FreeMonthService::class)->grant($membership, $months, $reason, ActedBy::person($this->people->person()), null);
        $this->assertInstanceOf(FreeMonthGrant::class, $grant);
        $this->grants[] = $grant->public_id;

        return $grant;
    }

    /**
     * Ask for a change of plan in a term a free month covers, as an admin, after its preview: the preview says it
     * takes effect at the term's end and charges and gives back nothing, and the change is made for that day.
     *
     * @param  Membership  $membership  The membership.
     * @param  Plan  $to  The plan.
     * @param  ?PlanChangeTimeframe  $asked  The way asked: now for a move down, none for any other.
     * @param  string  $termEnd  The day after the free term.
     */
    private function changeInFreeMonth(Membership $membership, Plan $to, ?PlanChangeTimeframe $asked, string $termEnd): MembershipPlanChange
    {
        $changes = $this->app->make(MembershipPlanChanges::class);
        $preview = $changes->preview($membership, $to, true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertSame([PlanChangeTimeframe::TermEnd, $termEnd, $termEnd, 0, null], [$preview->timeframe, $preview->effectiveOn, $preview->atTermEnd, $preview->amountDue(), $preview->refundTo], 'The preview says it takes effect at the end of the free term, with nothing charged.');
        $change = $changes->change($membership, $to, $asked, $preview->effectiveOn, null, new Money(0, self::CURRENCY), ActedBy::person($this->people->person()), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);

        return $change;
    }

    /**
     * Assert a change waits for the end of the free term and nothing is charged, owed, credited or refunded.
     *
     * @param  Person  $payer  The payer.
     * @param  MembershipPlanChange  $change  The change.
     * @param  string  $termEnd  The day after the free term.
     * @param  PlanChangeState  $state  Where the change stands: scheduled, or removed once its member took it back.
     */
    private function assertNothingMovedFor(Person $payer, MembershipPlanChange $change, string $termEnd, PlanChangeState $state = PlanChangeState::Scheduled): void
    {
        $this->work();
        $this->assertSame([$state, $termEnd, null, null], [$change->state, $change->effective_on, $change->invoice_id, $change->charge_id], 'It is held for the end of the term, with no invoice and no charge.');
        $this->assertSame(0, (int) $this->stored(Charge::class)->where('person_id', $payer->id)->sum('amount'), 'Nothing is charged.');
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count(), 'No credit is made.');
        $this->assertSame(0, $this->stored(Refund::class)->whereIn('payment_id', $this->stored(Payment::class)->where('payer_person_id', $payer->id)->select('id'))->count(), 'Nothing is refunded.');
    }

    /**
     * The free months a membership has left.
     *
     * @param  Membership  $membership  The membership.
     */
    private function left(Membership $membership): int
    {
        return $this->app->make(FreeMonthCounts::class)->leftOf([$membership])[$membership->id];
    }

    /**
     * A line's price changes: amount, reason and rule, in order.
     *
     * @param  InvoiceLine  $line  The line.
     * @return list<array{0: int, 1: string, 2: string}>
     */
    private function changesOf(InvoiceLine $line): array
    {
        return array_values(array_map(static fn (InvoiceLinePriceChange $change): array => [$change->amount, $change->reason, $change->rule], $this->stored(InvoiceLinePriceChange::class)->where('invoice_line_id', $line->id)->orderBy('position')->get()->all()));
    }

    /**
     * A plan for a household of up to four.
     */
    private function familyPlan(): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Household Plan '.$this->ids->next()->value,
            price: new Money(6000, self::CURRENCY),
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
     * A payer's account, as a caller reads it.
     *
     * @param  Person  $payer  The payer.
     * @param  array<string, string>  $headers  The caller.
     * @return array<string, mixed>
     */
    private function account(Person $payer, array $headers): array
    {
        $account = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $headers)->assertStatus(200)->json();
        $this->assertIsArray($account);

        return $account;
    }

    /**
     * The renewals expected of one membership between two days, as the list gives them.
     *
     * @param  array<string, string>  $headers  The caller.
     * @param  Membership  $membership  The membership.
     * @param  string  $from  The first day.
     * @param  string  $until  The last day.
     * @return list<array<string, mixed>>
     */
    private function expected(array $headers, Membership $membership, string $from, string $until): array
    {
        $items = $this->callOperation('GET', '/api/v1/upcomingRenewals?from='.$from.'&until='.$until, headers: $headers)->assertStatus(200)->json('items');
        $this->assertIsArray($items);

        return array_values(array_filter($items, static fn (array $item): bool => in_array($membership->public_id, array_column($item['things'], 'forId'), true)));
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
     * The rows of income by type, the tax report and the accounting file for one day, each cell as it is,
     * an amount in minor units in place of its money.
     *
     * @param  string  $day  The day.
     * @return array<string, list<list<mixed>>>
     */
    private function moneyReports(string $day): array
    {
        $query = new ReportQuery($day, $day, $this->app->make(MembershipDays::class)->momentOf($day));
        $read = [];
        foreach ([IncomeByTypeReport::class, SalesTaxReport::class, AccountingExportReport::class] as $report) {
            $read[$report] = array_map(static fn (ReportRowValues $row): array => array_values(array_map(static fn (mixed $cell): mixed => $cell instanceof Money ? $cell->amount : $cell, $row->cells)), $this->app->make($report)->rows($query, 100000));
        }

        return $read;
    }

    /**
     * The ledger's reader.
     */
    private function reader(): LedgerReader
    {
        return $this->app->make(LedgerReader::class);
    }
}
