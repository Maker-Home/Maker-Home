<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\PlanTerm;
use App\Http\Resources\Billing\BillingDueThing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Billing\BillingAccounts;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\FreeMonthService;
use App\Services\Memberships\PlanService;
use App\Services\People\SignInAddressService;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * What the renewals expected cost (docs/design.md PAY-33, REP-4): the same number of statements for a few
 * payers as for many, each payer of a set with a case of its own: a monthly renewal, one held by a
 * subscription at the payment company, one a free month covers, a yearly one a free month pushes, one
 * renewing by invoice, a household's, and a taxed item due beside dues.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RenewalsExpectedStatementsTest extends BillingTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The ledger's base sets every part's handler of a paid line aside; the items' is put back, so an
        // item taken is paid as it always is.
        foreach ([InvoiceLineType::ItemTerm, InvoiceLineType::Donation] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        }
    }

    public function test_the_renewals_expected_cost_the_same_for_a_few_payers_and_for_many(): void
    {
        $today = $this->billingToday();
        $until = MembershipTermDays::after($today, 45);
        $this->payerSet($today);
        $few = $this->statementsOf($today, $until);
        $this->payerSet($today);
        $this->payerSet($today);

        $this->assertSame($few, $this->statementsOf($today, $until));
    }

    public function test_each_case_is_listed_on_its_day_at_its_list_price_with_another_set_of_payers_beside_it(): void
    {
        $today = $this->billingToday();
        $due = MembershipTermDays::after($today, 3);
        $billingDay = new BillingDay($due);
        $next = $billingDay->monthsAfter($due, 1);
        $set = $this->payerSet($today);
        $this->payerSet($today);
        $yearMonth = Proration::partTermThrough(new Term($billingDay, PlanTerm::Yearly, $due), $due, MembershipTermDays::lastOf($billingDay, $due), new Money(30000, self::CURRENCY))->amount->amount;
        [$held, $heldMembership, $heldOn] = $set['held'];
        $item = static fn (string $forId, int $price, string $startsOn, bool $free = false, bool $byInvoice = false, array $reasons = []): array => [$forId, $price, $startsOn, $free, $byInvoice, $reasons];

        $expected = [];
        foreach ($this->app->make(BillingAccounts::class)->expectedRenewals($today, MembershipTermDays::after($today, 45)) as $renewal) {
            $expected[$renewal->payerId][] = [$renewal->dueOn, array_map(static fn (BillingDueThing $thing): array => [$thing->forId, $thing->listPrice->amount, $thing->termStartsOn, $thing->freeMonth, $thing->renewsByInvoice, array_map(static fn (RenewalHoldReason $reason): string => $reason->value, $thing->renewalHoldReasons)], $renewal->things), $renewal->listTotal->amount];
        }

        $this->assertSame([[$due, [$item($set['monthly'][1], 2500, $due)], 2500]], $expected[$set['monthly'][0]->public_id]);
        $this->assertSame([[$heldOn, [$item($heldMembership, 2500, $heldOn, reasons: ['legacySubscription'])], 0]], $expected[$held->public_id], 'A held renewal is listed on its day and left out of the total.');
        $this->assertSame([[$due, [$item($set['freeMonth'][1], 2500, $due, true)], 0], [$next, [$item($set['freeMonth'][1], 2500, $next)], 2500]], $expected[$set['freeMonth'][0]->public_id], 'A free month is listed, marked and left out; the next is charged.');
        $this->assertSame([[$due, [$item($set['yearly'][1], $yearMonth, $due, true)], 0], [$next, [$item($set['yearly'][1], 30000, $next)], 30000]], $expected[$set['yearly'][0]->public_id], 'A yearly member\'s month is free and the year follows a month later.');
        $this->assertSame([[$due, [$item($set['byInvoice'][1], 2500, $due, byInvoice: true)], 2500]], $expected[$set['byInvoice'][0]->public_id]);
        $this->assertSame([[$due, [$item($set['household'][1], 6000, $due)], 6000]], $expected[$set['household'][0]->public_id], 'A household\'s renewal is listed under its payer.');
        $this->assertSame([[$due, [$item($set['item'][1], 2500, $due), $item($set['item'][2], 700, $due)], 3200]], $expected[$set['item'][0]->public_id], 'An item due on the day is listed beside the dues.');
    }

    /**
     * One payer of each case, each with a renewal on a day of the coming weeks.
     *
     * @param  string  $today  Today, `Y-m-d`.
     * @return array{monthly: array{0: Person, 1: string}, held: array{0: Person, 1: string, 2: string}, freeMonth: array{0: Person, 1: string}, yearly: array{0: Person, 1: string}, byInvoice: array{0: Person, 1: string}, household: array{0: Person, 1: string}, item: array{0: Person, 1: string, 2: string}} Each case's payer, its membership's public id, and the day its held renewal falls due or its item's public id.
     */
    private function payerSet(string $today): array
    {
        $due = MembershipTermDays::after($today, 3);
        $paid = fn (Person $payer, Plan $plan): Membership => $this->paidMembership($payer, $plan, MembershipTermDays::monthBefore($due), MembershipTermDays::after($today, 2));
        $monthly = $this->payer();
        $held = $this->payer();
        [$heldMembership, $heldOn] = $this->heldByLegacySubscription($held, $today);
        $freePayer = $this->payer();
        $free = $paid($freePayer, $this->planOf());
        $this->giveFreeMonths($free, 1);
        $yearlyPayer = $this->payer();
        $yearly = $paid($yearlyPayer, $this->planOf(PlanTerm::Yearly, 30000));
        $this->giveFreeMonths($yearly, 1);
        $byInvoicePayer = $this->payer();
        $byInvoice = $paid($byInvoicePayer, $this->planOf());
        $this->app->make(RenewalsByInvoice::class)->change($byInvoice, true);
        ['household' => $household, 'payer' => $householdPayer] = $this->people->household();
        $this->savedFake($householdPayer, $this->plugin);
        $family = $this->app->make(MembershipRepository::class)->create(new NewMembership($householdPayer, $this->familyPlan(), household: $household));
        $this->assertInstanceOf(Membership::class, $family);
        $this->firstTerm($householdPayer, $family, MembershipTermDays::monthBefore($due), MembershipTermDays::after($today, 2), 6000);
        $holder = $this->payer();

        return [
            'monthly' => [$monthly, $paid($monthly, $this->planOf())->public_id],
            'held' => [$held, $heldMembership->public_id, $heldOn],
            'freeMonth' => [$freePayer, $free->public_id],
            'yearly' => [$yearlyPayer, $yearly->public_id],
            'byInvoice' => [$byInvoicePayer, $byInvoice->public_id],
            'household' => [$householdPayer, $family->public_id],
            'item' => [$holder, $paid($holder, $this->planOf())->public_id, $this->taxedItemTaken($holder)],
        ];
    }

    /**
     * How many statements the renewals expected between two days cost, read the second time.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $until  The last day, `Y-m-d`.
     */
    private function statementsOf(string $from, string $until): int
    {
        $accounts = $this->app->make(BillingAccounts::class);
        $this->assertNotSame([], $accounts->expectedRenewals($from, $until));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $accounts->expectedRenewals($from, $until);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * A membership of a payer that a subscription at the payment company paid the term of, so the next
     * renewal is held.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $today  Today, `Y-m-d`.
     * @return array{0: Membership, 1: string} The membership, and the day its held renewal falls due.
     */
    private function heldByLegacySubscription(Person $payer, string $today): array
    {
        $email = 'held-'.$this->ids->next()->value.'@example.org';
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(SignInAddressService::class)->changeOwnAddress($payer, $email)));
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->assertTrue($this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): true|Refusal => DB::transaction(fn (): true|Refusal => $this->app->make(SubscriptionReports::class)->record(
            $this->plugin,
            new SubscriptionReport(SubscriptionReportType::PaymentReceived, 'I-HELD-'.$this->ids->next()->value, CarbonImmutable::now()->toDateTimeImmutable(), 'PAY-HELD-'.$this->ids->next()->value, 'Completed', new Money(2500, self::CURRENCY), 1, $email),
        ))));
        $paidThrough = (string) $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
        $this->assertGreaterThan($today, $paidThrough);

        return [$membership, MembershipTermDays::after($paidThrough, 1)];
    }

    /**
     * Give a membership free months.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $months  How many.
     */
    private function giveFreeMonths(Membership $membership, int $months): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(FreeMonthService::class)->grant($membership, $months, 'Thank you for running the open house.', ActedBy::person($this->people->person()), null));
    }

    /**
     * A monthly item in a taxed class, taken and paid by a holder in good standing.
     *
     * @param  Person  $holder  The holder.
     * @return string The holding's public id.
     */
    private function taxedItemTaken(Person $holder): string
    {
        $class = $this->app->make(PricingFixture::class)->taxClass(['Sales tax' => 60000]);
        $items = $this->app->make(ItemFixture::class);
        $taken = $this->app->make(RecurringItemFixture::class)->taken($holder, $items->term($items->item(monthly: 700, numbered: false, taxClassKey: $class->key), ItemPriceTerm::Monthly));
        $this->work();
        $this->assertNotNull($taken->holding);

        return $taken->holding->public_id;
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
}
