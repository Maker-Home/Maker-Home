<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Billing\EndedTerms;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Renewing a holding that is no longer included (docs/design.md SVC-4, SVC-11, PAY-16, PAY-19, PAY-33),
 * the clock stopped: a unit included with a plan whose row was taken off is renewed in grace, and again
 * once expired, charged from today to the day before its next billing day, prorated, and once paid it is
 * a paid holding the billing schedule bills on its next due day and not before, on a billing day, for a
 * holding expired for months, at a monthly price and counted from a day of its own alike; the person who pays for
 * its holder renews it once, a holder who does not pay orders no charge on the payer's method, and anyone
 * else, an admin and a key among them since no role gives the take permission, renews nothing; with room again on a row it is covered without charge; each refusal holds once; a renewal whose
 * charge fails voids its line and leaves the holding as it was, with no case; one asked on the last day of
 * grace is paid when its charge is sent after midnight; a donation is never renewed; its unit is not found empty while it is under
 * way, and one found empty is not renewed; and the answer says whether
 * it may be renewed and what renewing it would charge the caller.
 */
final class RenewRecurringItemTest extends IncludedUnitsTestCase
{
    /** The price of a year of the item. */
    private const int YEARLY = 6000;

    /** What an admin who would renew it for a member holds. */
    private const array ADMIN = [Permission::MembersRecurringItemTake, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView];

    public function test_a_holding_no_longer_included_is_renewed_in_grace_charged_to_the_day_before_its_next_billing_day_and_then_billed_by_the_schedule(): void
    {
        [$member, $holding] = $this->lapsed();
        $this->onDay(25);
        [, $own] = $this->signedIn(person: $member);
        [$startsOn, $endsOn, $cost] = $this->expected($holding);
        $this->assertSame(RecurringItemState::Grace, $this->stateOf($holding));

        $this->read($holding, $own)->assertJsonPath('renewable', true)->assertJsonPath('yours.renewal.startsOn', $startsOn)->assertJsonPath('yours.renewal.endsOn', $endsOn)
            ->assertJsonPath('yours.renewal.total.amount', $cost)->assertJsonPath('yours.renewal.charges', true)->assertJsonPath('yours.renewal.includedWith', null);
        $renewed = $this->renew($holding, $own)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('recurringItem.id', $holding->public_id)->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.amount.amount', $cost)
            ->assertJsonPath('recurringItem.renewable', false)->assertJsonPath('recurringItem.yours.renewal', null);

        $line = $this->lineOf($holding);
        $this->assertSame([$startsOn, $endsOn, $cost], [$line->term_starts_on, $line->term_ends_on, $line->amount], 'Today to the day before the next billing day, prorated.');
        $charge = $this->stored(Charge::class)->where('public_id', $renewed->json('charge.id'))->sole();
        $this->assertSame([PaymentsChargeOrigin::ItemTaken, $member->id, null], [$charge->origin, $charge->person_id, $charge->ordered_by_person_id]);
        $this->assertStringStartsWith(RecurringItems::RENEWAL_ORIGIN_KEY_PREFIX, (string) $charge->origin_key, 'Its origin key is a renewal\'s own.');
        $this->assertSame($charge->origin_key, $this->stored(Invoice::class)->whereKey($line->invoice_id)->sole()->origin_key);

        $this->work();

        $periods = $this->periodsOf($holding);
        $this->assertCount(2, $periods);
        $this->assertSame([$startsOn, $endsOn, $line->id, null], [$periods[1]->starts_on, $periods[1]->ends_on, $periods[1]->invoice_line_id, $periods[1]->item_included_unit_id], 'The period has its line and is paid, not included.');
        $this->assertSame(RecurringItemState::Active, $this->stateOf($holding));
        $this->assertSame(1, $this->hooksOfHolding('recurringItem.renewed', $holding->public_id));
        $next = MembershipFacts::addDays($endsOn, 1);
        $this->assertSame([], $this->dueFor($member, $endsOn), 'Not billed before its next due day.');
        $this->assertSame([$holding->public_id], $this->dueFor($member, $next), 'Billed by the schedule on its next due day, as a paid holding.');
        $this->assertTrue((new BillingDay($holding->counted_from))->isOn($next), 'Its next due day is a billing day.');
    }

    public function test_a_renewal_spends_the_payers_credit_first_and_charges_the_rest(): void
    {
        [$member, $holding] = $this->lapsed();
        $this->onDay(25);
        [, $own] = $this->signedIn(person: $member);
        [, , $cost] = $this->expected($holding);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($member, new Money(1000, 'USD'), 'A sample credit.')));

        $this->read($holding, $own)->assertJsonPath('yours.renewal.total.amount', $cost)->assertJsonPath('yours.renewal.creditApplied.amount', 1000)->assertJsonPath('yours.renewal.amountDue.amount', $cost - 1000);
        $this->renew($holding, $own, ['expectedTotal' => ['amount' => $cost, 'currency' => 'USD']])->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $cost - 1000);
        $this->renew($holding, $own)->assertStatus(202)->assertJsonPath('charge.amount.amount', $cost - 1000);

        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member));
        $this->work();
        $this->assertSame(RecurringItemState::Active, $this->stateOf($holding));
        $this->assertSame(0, $this->app->make(LedgerReader::class)->figures([$this->lineOf($holding)->id])[$this->lineOf($holding)->id]->owed());
    }

    public function test_a_renewal_the_payers_credit_covers_is_given_at_once_with_no_charge(): void
    {
        [$member, $holding] = $this->lapsed();
        $this->onDay(25);
        [, $own] = $this->signedIn(person: $member);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($member, new Money(self::YEARLY, 'USD'), 'A sample credit.')));
        $this->read($holding, $own)->assertJsonPath('yours.renewal.amountDue.amount', 0);

        $this->renew($holding, $own)->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('recurringItem.state', 'active');

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->where('origin_key', 'like', RecurringItems::RENEWAL_ORIGIN_KEY_PREFIX.'%')->count(), 'No charge is ordered.');
        $this->assertSame(RecurringItemState::Active, $this->stateOf($holding));
    }

    public function test_an_expired_holding_whose_unit_was_not_found_empty_is_renewed_the_same_way(): void
    {
        [$member, $holding] = $this->lapsed();
        $this->onDay(40);
        $this->assertSame(RecurringItemState::Expired, $this->stateOf($holding));
        [, $own] = $this->signedIn(person: $member);
        [$startsOn, $endsOn, $cost] = $this->expected($holding);

        $this->read($holding, $own)->assertJsonPath('renewable', true)->assertJsonPath('yours.renewal.total.amount', $cost);
        $this->renew($holding, $own)->assertStatus(202)->assertJsonPath('charge.amount.amount', $cost);
        $ended = $this->app->make(EndedTerms::class);
        $this->assertFalse($ended->hasEnded($this->lineOf($holding)), 'A term begun after it expired is the renewal\'s, and is paid.');
        $late = new InvoiceLine(['type' => InvoiceLineType::ItemTerm, 'for_record' => $holding->public_id, 'term_starts_on' => $this->dayOf(21), 'term_ends_on' => $this->dayOf(30), 'invoice_id' => $this->lineOf($holding)->invoice_id]);
        $this->assertTrue($ended->hasEnded($late), 'A term begun before it expired has ended, and is not paid.');
        $this->work();

        $this->assertSame([$startsOn, $endsOn], [$this->periodsOf($holding)[1]->starts_on, $this->periodsOf($holding)[1]->ends_on]);
        $this->assertSame(RecurringItemState::Active, $this->stateOf($holding));
        $this->assertSame($holding->item_unit_id, $this->stored(RecurringItem::class)->whereKey($holding->id)->sole()->item_unit_id, 'It keeps its unit.');
        $this->assertSame([$holding->public_id], $this->dueFor($member, MembershipFacts::addDays($endsOn, 1)));
    }

    public function test_the_payer_renews_it_a_holder_who_does_not_pay_orders_no_charge_and_anyone_else_is_not_found(): void
    {
        $plan = $this->fixture->plan(3);
        $item = $this->including($plan, 2);
        $family = $this->family($plan);
        [$payer, $adult] = [$family['payer'], $family['adult']];
        $held = [];
        for ($taken = 0; $taken < 2; $taken++) {
            $holding = $this->holdings->taken($adult, $this->yearly($item), $payer)->holding;
            $this->assertInstanceOf(RecurringItem::class, $holding);
            $held[] = $holding;
        }
        $this->paidAgain($family['membership'], 50, 21);
        $this->setIncluded($item, []);
        $this->onDay(25);
        [$byPayer, $byAdult] = $held;
        [, $other] = $this->signedIn(person: $this->member());
        [, $admin] = $this->signedIn(self::ADMIN);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);

        $notFound = $this->renew($byPayer, $other)->assertStatus(404);
        $this->assertSame($notFound->getContent(), $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$this->unknownId()->value.'/renew', null, $other)->assertStatus(404)->getContent());
        foreach (['an admin' => $admin, 'a key' => KeysAlone::headers($made)] as $who => $headers) {
            $this->assertContains($this->renew($byPayer, $headers)->getStatusCode(), [403, 404], "No role gives the take permission, so {$who} renews nothing.");
        }
        [, $asAdult] = $this->signedIn(person: $adult);
        $this->renew($byAdult, $asAdult)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.pay');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nobody but the payer charges the payer\'s method.');

        [, $asPayer] = $this->signedIn(person: $payer);
        $headers = [...$asPayer, 'Idempotency-Key' => 'renew-'.$this->unknownId()->value];
        $this->freshKeyForEachWrite = false;
        $shown = $this->shownRenewal($byPayer->public_id, $headers);
        $paid = $this->renew($byPayer, $headers, $shown)->assertStatus(202);
        $this->renew($byPayer, $headers, $shown)->assertStatus(202)->assertJsonPath('charge.id', $paid->json('charge.id'));
        $charge = $this->stored(Charge::class)->where('public_id', $paid->json('charge.id'))->sole();
        $this->assertSame([$payer->id, null, true], [$charge->person_id, $charge->ordered_by_person_id, $charge->payer_present], 'The payer pays their own, once.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->work();
        $this->assertSame(RecurringItemState::Active, $this->stateOf($byPayer));
    }

    public function test_with_room_again_on_a_row_it_is_covered_without_charge(): void
    {
        [$member, $holding, $item, $plan] = $this->lapsed();
        $this->setIncluded($item, [$plan->public_id => 1]);
        $this->onDay(25);
        [, $own] = $this->signedIn(person: $member);
        [$startsOn] = $this->expected($holding);

        $this->read($holding, $own)->assertJsonPath('yours.renewal.charges', false)->assertJsonPath('yours.renewal.total.amount', 0)->assertJsonPath('yours.renewal.includedWith.plan.id', $plan->public_id)
            ->assertJsonPath('yours.renewal.endsOn', $this->dayOf(50));
        $this->renew($holding, $own)->assertStatus(202)->assertJsonPath('charge', null)->assertJsonPath('recurringItem.state', 'active')->assertJsonPath('recurringItem.includedWith.plan.id', $plan->public_id);

        $periods = $this->periodsOf($holding);
        $this->assertSame([$startsOn, $this->dayOf(50), null], [$periods[1]->starts_on, $periods[1]->ends_on, $periods[1]->invoice_line_id], 'Covered from today to the membership\'s last paid day.');
        $this->assertNotSame($periods[0]->item_included_unit_id, $periods[1]->item_included_unit_id, 'Under the row offered now.');
        $this->assertNotNull($periods[1]->item_included_unit_id);
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), 'Nothing is raised.');
    }

    public function test_each_refusal_holds_once(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 6);
        [$member, $membership] = $this->onPlan($plan);
        [, $own] = $this->signedIn(person: $member);
        $active = $this->take($member, $item)->holding;
        $openLine = $this->take($member, $item)->holding;
        $notNumbered = $this->items->item(numbered: false);
        $asked = $this->take($member, $item)->holding;
        $emptied = $this->take($member, $item)->holding;
        $twice = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $active);
        $this->assertInstanceOf(RecurringItem::class, $openLine);
        $this->assertInstanceOf(RecurringItem::class, $asked);
        $this->assertInstanceOf(RecurringItem::class, $emptied);
        $this->assertInstanceOf(RecurringItem::class, $twice);
        $this->paidAgain($membership, 50, 21);
        $this->setIncluded($item, []);

        $this->renew($active, $own)->assertStatus(409)->assertJsonPath('error.code', 'recurringItemStillRuns')->assertJsonPath('error.message', 'This is still yours, so there is nothing to renew yet.');

        $this->onDay(25);
        $raised = $this->app->make(Ledger::class)->raise(new NewInvoice($member, LedgerInvoiceType::Renewal, [new PricedLine(new DueItem(InvoiceLineType::ItemTerm, $openLine->public_id, 'A tote', new Money(500, 'USD'), new LineTerm($this->dayOf(21), $this->dayOf(30))))], $this->dayOf(25)));
        $this->assertInstanceOf(Invoice::class, $raised);
        $this->renew($openLine, $own)->assertStatus(409)->assertJsonPath('error.code', 'recurringItemStillRuns')->assertJsonPath('error.message', 'You can\'t renew this until its last payment is settled.');

        $this->writer()->end($asked);
        $this->renew($asked, $own)->assertStatus(409)->assertJsonPath('error.code', 'recurringItemEnded')->assertJsonPath('error.message', 'This has ended, so it can\'t be renewed. Take the item again from the Store.');

        $this->onDay(40);
        $unit = $this->stored(ItemUnit::class)->whereKey($emptied->item_unit_id)->sole();
        $this->assertNotInstanceOf(Refusal::class, $this->writer()->confirmEmpty($unit, ActedBy::system()));
        $this->renew($emptied, $own)->assertStatus(409)->assertJsonPath('error.code', 'recurringItemEnded');

        $this->renew($twice, $own)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->renew($twice, $own)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', 'You can\'t renew this until your payment for it has gone through.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'The second renewal charges nothing.');

        $failing = $this->member('neverWorks');
        $taken = $this->holdings->taken($failing, $this->yearly($notNumbered));
        $this->assertInstanceOf(RecurringItem::class, $taken->holding);
        $this->work();
        $this->assertNotNull($this->stored(RecurringItem::class)->whereKey($taken->holding->id)->sole()->undone_at);
        [, $asFailing] = $this->signedIn(person: $failing);
        $this->renew($taken->holding, $asFailing)->assertStatus(409)->assertJsonPath('error.code', 'recurringItemEnded');
    }

    public function test_a_holder_not_in_good_standing_or_without_a_saved_method_is_refused(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 2);
        [$lapsing] = $this->onPlan($plan);
        $notGood = $this->take($lapsing, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $notGood);
        $unsaved = $this->people->withSignIn();
        $membership = $this->fixture->inGoodStanding($plan, $unsaved);
        $noMethod = $this->take($unsaved, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $noMethod);
        $this->paidAgain($membership, 50, 21);
        $this->setIncluded($item, []);
        $this->onDay(25);

        [, $asLapsing] = $this->signedIn(person: $lapsing);
        $this->renew($notGood, $asLapsing)->assertStatus(422)->assertJsonPath('error.code', 'notInGoodStanding')->assertJsonPath('error.message', 'You can\'t renew this until your membership is in good standing.');
        [, $asUnsaved] = $this->signedIn(person: $unsaved);
        $this->renew($noMethod, $asUnsaved)->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');
        $this->assertSame(0, $this->stored(Invoice::class)->whereIn('payer_person_id', [$lapsing->id, $unsaved->id])->count(), 'Nothing is written where it refuses.');
    }

    public function test_a_failed_renewal_voids_its_line_and_leaves_the_holding_as_it_was_with_no_case(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        $member = $this->people->withSignIn();
        $membership = $this->fixture->inGoodStanding($plan, $member);
        $this->savedFake($member, $this->plugin, 'neverWorks');
        $holding = $this->take($member, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->paidAgain($membership, 50, 21);
        $this->setIncluded($item, []);
        $this->onDay(25);
        [, $own] = $this->signedIn(person: $member);

        $renewed = $this->renew($holding, $own)->assertStatus(202);
        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->where('public_id', $renewed->json('charge.id'))->sole()->state);
        $line = $this->lineOf($holding);
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->where('type', 'void')->count(), 'Its line is voided.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($this->stored(Invoice::class)->whereKey($line->invoice_id)->sole())->owed());
        $stored = $this->stored(RecurringItem::class)->whereKey($holding->id)->sole();
        $this->assertNull($stored->undone_at, 'The holding is not undone.');
        $this->assertCount(1, $this->periodsOf($holding), 'Nothing is recorded for it.');
        $this->assertSame(RecurringItemState::Grace, $this->stateOf($holding));
        $this->assertSame($holding->item_unit_id, $stored->item_unit_id);
        $this->assertSame(0, $this->stored(RecoveryCase::class)->where('payer_person_id', $member->id)->count(), 'No case is opened.');
        $this->read($holding, $own)->assertJsonPath('renewable', true);
    }

    public function test_renewable_and_the_renewal_in_each_state_and_none_for_a_caller_who_may_not_renew(): void
    {
        [$member, $holding] = $this->lapsed();
        [, $own] = $this->signedIn(person: $member);
        [, $personal] = $this->signedInWithPersonalToken(person: $member);

        $this->read($holding, $own)->assertJsonPath('state', 'active')->assertJsonPath('renewable', false)->assertJsonPath('yours.renewal', null);

        $this->onDay(25);
        [, $viewer] = $this->signedIn([Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);
        $this->read($holding, $own)->assertJsonPath('state', 'grace')->assertJsonPath('renewable', true)->assertJsonPath('yours.renewal.charges', true);
        $this->read($holding, $personal)->assertJsonPath('yours.renewal.charges', true);
        $this->read($holding, $viewer)->assertJsonPath('renewable', true)->assertJsonPath('yours.renewal', null)->assertJsonPath('yours.mayEnd', false);
        $rows = (array) $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/recurringItems', headers: $own)->assertStatus(200)->json('items');
        $row = array_values(array_filter($rows, static fn (mixed $row): bool => is_array($row) && $row['id'] === $holding->public_id))[0];
        $this->assertTrue($row['renewable'], 'A row of a list says it.');

        $this->onDay(40);
        $this->read($holding, $own)->assertJsonPath('state', 'expired')->assertJsonPath('renewable', true)->assertJsonPath('yours.renewal.startsOn', $this->dayOf(40));

        $this->renew($holding, $personal)->assertStatus(202);
        $this->read($holding, $own)->assertJsonPath('renewable', false)->assertJsonPath('yours.renewal', null);

        $this->writer()->end($holding);
        $this->work();
        $this->read($holding, $own)->assertJsonPath('renewable', false)->assertJsonPath('yours.renewal', null);
    }

    public function test_a_donation_in_grace_or_expired_is_not_renewable_and_is_refused_with_nothing_charged(): void
    {
        $giver = $this->member();
        $donation = $this->writer()->switchToHere($this->holdings->brought($giver, $this->items->term($this->items->donation(once: null, monthly: 700), ItemPriceTerm::Monthly), null, -1));

        foreach (['grace' => 0, 'expired' => 60] as $state => $days) {
            $this->onDay($days);
            [, $own] = $this->signedIn(person: $giver);
            $this->read($donation, $own)->assertJsonPath('state', $state)->assertJsonPath('renewable', false)->assertJsonPath('yours.renewal', null);
            $this->renew($donation, $own)->assertStatus(409)->assertJsonPath('error.code', 'recurringItemNotRenewable')->assertJsonPath('error.message', 'A donation can\'t be renewed. Give again from the Store.');
        }
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $giver->id)->count(), 'Nothing is charged.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $giver->id)->count());
    }

    public function test_a_renewal_on_the_billing_day_itself_charges_a_whole_term(): void
    {
        [$member, $holding] = $this->lapsed();
        $day = (new BillingDay($holding->counted_from))->onOrAfter($this->dayOf(21));
        $this->travelTo(CarbonImmutable::parse($day)->setTime(12, 0));

        $this->renewsAndIsBilledOnce($member, $holding);
    }

    public function test_a_holding_expired_for_months_is_renewed_from_today(): void
    {
        [$member, $holding, , , $membership] = $this->lapsed();
        $this->paidAgain($membership, 230, 51);
        $this->onDay(200);
        $this->assertSame(RecurringItemState::Expired, $this->stateOf($holding));

        $this->renewsAndIsBilledOnce($member, $holding);
    }

    public function test_a_monthly_holding_is_renewed_to_the_day_before_its_next_monthly_billing_day(): void
    {
        [$member, $holding] = $this->lapsed(PlanTerm::Monthly);
        $this->onDay(25);

        $this->renewsAndIsBilledOnce($member, $holding, PlanTerm::Monthly, 600);
    }

    public function test_a_holding_counted_from_another_day_than_its_account_s_billing_day_keeps_its_own(): void
    {
        [$member, $holding] = $this->lapsed();
        DB::transaction(function () use ($holding): void {
            $stored = $this->stored(RecurringItem::class)->whereKey($holding->id)->sole();
            $stored->counted_from = $this->dayOf(-3);
            $stored->save();
        });
        $this->onDay(25);

        $endsOn = $this->renewsAndIsBilledOnce($member, $holding);
        $this->assertTrue((new BillingDay($this->dayOf(-3)))->isOn(MembershipFacts::addDays($endsOn, 1)), 'Its next due day is a billing day of its own.');
    }

    public function test_a_renewal_asked_on_the_last_day_of_grace_whose_charge_is_sent_after_midnight_goes_through(): void
    {
        [$member, $holding] = $this->lapsed();
        $midnight = CarbonImmutable::instance($this->app->make(MembershipDays::class)->startOf($this->dayOf(35)));
        $this->travelTo($midnight->subMinute());
        [, $own] = $this->signedIn(person: $member);
        $this->renew($holding, $own)->assertStatus(202);

        $this->travelTo(now()->addMinutes(2));
        $this->assertSame([RecurringItemState::Expired, $this->dayOf(35)], [$this->stateOf($holding), $this->app->make(MembershipDays::class)->today()], 'Sent after midnight, once it has expired.');
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->where('person_id', $member->id)->sole()->state);
        $this->assertSame(RecurringItemState::Active, $this->stateOf($holding));
    }

    public function test_a_unit_is_not_found_empty_while_its_renewal_is_under_way_and_one_found_empty_is_not_renewed(): void
    {
        [$member, $holding] = $this->lapsed();
        [$other, $emptied] = $this->lapsed();
        $this->onDay(40);
        [, $own] = $this->signedIn(person: $member);
        [, $asOther] = $this->signedIn(person: $other);
        $this->renew($holding, $own)->assertStatus(202);

        $refused = $this->writer()->confirmEmpty($this->stored(ItemUnit::class)->whereKey($holding->item_unit_id)->sole(), ActedBy::system());
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('recurringItemStillRuns', $refused->code->value, 'Not while the renewal\'s charge is under way.');
        $this->work();
        $this->assertSame(RecurringItemState::Active, $this->stateOf($holding));

        $this->assertNotInstanceOf(Refusal::class, $this->writer()->confirmEmpty($this->stored(ItemUnit::class)->whereKey($emptied->item_unit_id)->sole(), ActedBy::system()));
        $this->renew($emptied, $asOther)->assertStatus(409)->assertJsonPath('error.code', 'recurringItemEnded');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $other->id)->count(), 'Nothing is charged.');
    }

    /**
     * Renew a holding as its holder today, and hold that it is charged from today to the day before its
     * next billing day, then paid, and billed by the schedule on its next due day and not before.
     *
     * @param  Person  $member  Its holder, who pays.
     * @param  RecurringItem  $holding  The holding, renewable today.
     * @param  PlanTerm  $term  Its price's term.
     * @param  int  $price  What a whole term costs.
     * @return string The last day the renewal paid for, `Y-m-d`.
     */
    private function renewsAndIsBilledOnce(Person $member, RecurringItem $holding, PlanTerm $term = PlanTerm::Yearly, int $price = self::YEARLY): string
    {
        [, $own] = $this->signedIn(person: $member);
        [$startsOn, $endsOn, $cost] = $this->expected($holding, $term, $price);
        $this->read($holding, $own)->assertJsonPath('yours.renewal.startsOn', $startsOn)->assertJsonPath('yours.renewal.endsOn', $endsOn)->assertJsonPath('yours.renewal.total.amount', $cost);
        $this->renew($holding, $own)->assertStatus(202)->assertJsonPath('charge.amount.amount', $cost);
        $line = $this->lineOf($holding);
        $this->assertSame([$startsOn, $endsOn, $cost], [$line->term_starts_on, $line->term_ends_on, $line->amount]);
        $this->work();
        $this->assertSame(RecurringItemState::Active, $this->stateOf($holding));
        $this->assertSame([], $this->dueFor($member, $endsOn), 'Not billed before its next due day.');
        $this->assertSame([$holding->public_id], $this->dueFor($member, MembershipFacts::addDays($endsOn, 1)), 'Billed on its next due day.');

        return $endsOn;
    }

    /**
     * A unit included with a plan whose row was then taken off: its holder on the plan, paid from ten days
     * ago to twenty days on and then on to fifty, with a saved method; its included term ends on day
     * twenty, and its item's grace on day thirty-four.
     *
     * @param  PlanTerm  $term  The price it is taken at.
     * @return array{0: Person, 1: RecurringItem, 2: Item, 3: Plan, 4: Membership}
     */
    private function lapsed(PlanTerm $term = PlanTerm::Yearly): array
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member, $membership] = $this->onPlan($plan);
        $holding = $this->holdings->taken($member, $this->items->term($item, $term))->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->assertSame($this->dayOf(20), $this->paidThroughOf($holding));
        $this->paidAgain($membership, 50, 21);
        $this->setIncluded($item, []);

        return [$member, $holding, $item, $plan, $membership];
    }

    /**
     * What renewing a holding today pays for and costs: from today to the day before its next billing day,
     * counted from the day its terms are counted from, prorated, and whole on a billing day.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  PlanTerm  $term  Its price's term.
     * @param  int  $price  What a whole term costs.
     * @return array{0: string, 1: string, 2: int} The first and last day, `Y-m-d`, and the cost.
     */
    private function expected(RecurringItem $holding, PlanTerm $term = PlanTerm::Yearly, int $price = self::YEARLY): array
    {
        $today = $this->app->make(MembershipDays::class)->today();
        $billingDay = new BillingDay($this->stored(RecurringItem::class)->whereKey($holding->id)->sole()->counted_from);
        $whole = new Term($billingDay, $term, $billingDay->onOrBefore($today));
        $cost = Proration::partTerm($whole, $today, new Money($price, 'USD'))->amount->amount;
        if ($billingDay->isOn($today)) {
            $this->assertSame($price, $cost, 'Whole on a billing day.');
        } else {
            $this->assertLessThan($price, $cost, 'Prorated.');
        }

        return [$today, $whole->lastDay, $cost];
    }

    /**
     * Renew a holding through the operation, sending the total given, or the one its read gives the caller now.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  ?array<string, mixed>  $body  The body to send; null for the one the read gives.
     * @return TestResponse<Response>
     */
    private function renew(RecurringItem $holding, array $headers, ?array $body = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/renew', $body ?? $this->shownRenewal($holding->public_id, $headers), $headers);
    }

    /**
     * Read a holding through the operation.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(RecurringItem $holding, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $headers)->assertStatus(200);
    }

    /**
     * Where a holding stands today.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function stateOf(RecurringItem $holding): RecurringItemState
    {
        return $this->app->make(RecurringItemReader::class)->view($this->stored(RecurringItem::class)->whereKey($holding->id)->sole())->stateOn($this->app->make(MembershipDays::class)->today());
    }

    /**
     * A holding's one line raised.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function lineOf(RecurringItem $holding): InvoiceLine
    {
        return $this->stored(InvoiceLine::class)->where('for_record', $holding->public_id)->where('type', InvoiceLineType::ItemTerm->value)->sole();
    }

    /**
     * The holdings the billing schedule bills a payer for on a day.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<string> The holdings' public ids.
     */
    private function dueFor(Person $payer, string $day): array
    {
        return array_map(static fn (DueItem $due): string => $due->forId, $this->app->make(RecurringItemDues::class)->itemsDue($payer->public_id, $day, MembershipBiller::Here));
    }
}
