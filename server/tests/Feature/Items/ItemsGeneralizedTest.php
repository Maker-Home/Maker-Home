<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Billing\VoidEndedTerms;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemReader;
use App\Services\Ledger\LedgerReader;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Items\ItemTake;
use App\Support\Items\ItemTaken;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\MembershipDetails;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Items made general (docs/design.md D307, POR-20, PAY-18, PAY-33, SVC-1, SVC-5): an item is a donation or
 * not, and is paid once or recurring. Making and changing an item refuse what only a donation may have, and
 * a price paid once on an item with numbered units, and take one on any other; a
 * price paid once raises one line charged to the saved method and holds nothing; a donation of a chosen
 * amount, given once or monthly, is charged whole on the day and then on that day each month, has ended at
 * once when stopped, and has expired with its line voided when unpaid past its grace; a lapsed membership
 * stops neither a tote nor a donation; a recurring item answers its own amount; an admin
 * assigns neither a donation nor a price paid once; and the list keeps to donations or to the other items.
 */
final class ItemsGeneralizedTest extends RecurringItemsTestCase
{
    public function test_making_and_changing_an_item_refuse_what_only_a_donation_may_have_and_sell_any_other_once(): void
    {
        [, $as] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $base = ['name' => 'Snacks', 'prices' => [['term' => 'monthly', 'price' => 500]], 'numbered' => false, 'takenBy' => 'anyone', 'gracePeriodSeconds' => 0];
        $before = DB::table('items')->count();

        $this->callOperation('POST', '/api/v1/items', [...$base, 'donation' => true, 'numbered' => true], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['numbered']]]);
        $this->callOperation('POST', '/api/v1/items', [...$base, 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'prices' => [['term' => 'once', 'price' => 500], ['term' => 'monthly', 'price' => 500]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.message', 'An item with numbered units is offered by the month or by the year.')
            ->assertJsonStructure(['error' => ['fields' => ['prices']]]);
        $this->callOperation('POST', '/api/v1/items', [...$base, 'prices' => [['term' => 'monthly', 'price' => null]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['prices']]]);
        $this->callOperation('POST', '/api/v1/items', [...$base, 'description' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['description']]]);
        $this->assertSame($before, DB::table('items')->count(), 'Nothing refused is made.');

        $made = $this->callOperation('POST', '/api/v1/items', [...$base, 'donation' => true, 'description' => 'Toward the snack shelf.', 'prices' => [['term' => 'monthly', 'price' => null], ['term' => 'once', 'price' => 500]]], $as)
            ->assertStatus(201)->assertJsonPath('donation', true)->assertJsonPath('description', 'Toward the snack shelf.')
            ->assertJsonPath('prices.0.term', 'once')->assertJsonPath('prices.0.price', ['amount' => 500, 'currency' => self::CURRENCY])
            ->assertJsonPath('prices.1.term', 'monthly')->assertJsonPath('prices.1.price', null);
        $donation = '/api/v1/items/'.$made->json('id');
        $this->callOperationFromRead('PATCH', $donation, ['donation' => false], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['donation']]]);
        $this->callOperationFromRead('PATCH', $donation, ['description' => null], $as)->assertStatus(200)->assertJsonPath('description', null)->assertJsonPath('donation', true);

        $this->callOperation('POST', '/api/v1/items', [...$base, 'name' => 'Sample pack '.$this->unknownId()->value, 'prices' => [['term' => 'monthly', 'price' => 300], ['term' => 'once', 'price' => 2500]]], $as)
            ->assertStatus(201)->assertJsonPath('donation', false)->assertJsonPath('numbered', false)
            ->assertJsonPath('prices.0.term', 'once')->assertJsonPath('prices.0.price', ['amount' => 2500, 'currency' => self::CURRENCY])
            ->assertJsonPath('prices.1.term', 'monthly')->assertJsonPath('prices.1.price.amount', 300);
        $pack = '/api/v1/items/'.$this->items->item(monthly: 600, numbered: false)->public_id;
        $this->callOperationFromRead('PATCH', $pack, ['prices' => [['term' => 'once', 'price' => 900], ['term' => 'yearly', 'price' => 6000]]], $as)
            ->assertStatus(200)->assertJsonPath('prices.0.term', 'once')->assertJsonPath('prices.0.price.amount', 900)->assertJsonPath('prices.0.offered', true);

        $tote = '/api/v1/items/'.$this->items->item(monthly: 600)->public_id;
        $this->callOperationFromRead('PATCH', $tote, ['prices' => [['term' => 'once', 'price' => 500]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['prices']]]);
        $this->callOperationFromRead('PATCH', $tote, ['prices' => [['term' => 'monthly', 'price' => null]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['prices']]]);
        $this->callOperation('GET', $tote, headers: $as)->assertJsonPath('prices.0.price.amount', 600)->assertJsonPath('donation', false);
    }

    public function test_a_price_paid_once_is_one_line_charged_to_the_saved_method_and_holds_nothing(): void
    {
        $giver = $this->nonmember();
        [, $as] = $this->signedIn(person: $giver);
        $snacks = $this->items->term($this->items->donation(once: 500, offersOnce: true), ItemPriceTerm::Once);
        $path = '/api/v1/people/'.$giver->public_id;
        $held = $this->stored(RecurringItem::class)->count();

        $this->callOperation('POST', $path.'/recurringItems/previewTake', ['itemPriceId' => $snacks->public_id], $as)->assertStatus(200)
            ->assertJsonPath('startsOn', null)->assertJsonPath('endsOn', null)->assertJsonPath('total.amount', 500)->assertJsonPath('charges', true);
        $response = $this->callOperation('POST', $path.'/recurringItems/take', $this->shownTake($giver->public_id, ['itemPriceId' => $snacks->public_id], $as), [...$as, 'Idempotency-Key' => 'once-'.$this->unknownId()->value])
            ->assertStatus(202)->assertJsonPath('recurringItem', null)->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.amount.amount', 500);

        $this->work();

        $this->assertSame($held, $this->stored(RecurringItem::class)->count(), 'A price paid once holds nothing.');
        $invoice = $this->stored(Invoice::class)->where('payer_person_id', $giver->id)->sole();
        $lines = $this->linesOf($invoice);
        $this->assertCount(1, $lines);
        $this->assertSame([InvoiceLineType::Donation, $snacks->item_id, 500, null], [$lines[0]->type, $this->stored(Item::class)->where('public_id', $lines[0]->for_record)->value('id'), $lines[0]->amount, $lines[0]->term_starts_on]);
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->where('public_id', $response->json('charge.id'))->sole()->state);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'The saved method paid it.');
    }

    public function test_a_donation_of_a_chosen_amount_given_once_and_the_amount_s_refusals(): void
    {
        $giver = $this->nonmember();
        [, $as] = $this->signedIn(person: $giver);
        $donation = $this->items->donation(once: null, monthly: 300);
        $any = $this->items->term($donation, ItemPriceTerm::Once);
        $set = $this->items->term($donation, ItemPriceTerm::Monthly);
        $path = '/api/v1/people/'.$giver->public_id.'/recurringItems/take';
        $key = fn (): array => [...$as, 'Idempotency-Key' => 'give-'.$this->unknownId()->value];

        $this->callOperation('POST', $path, $this->shownTake($giver->public_id, ['itemPriceId' => $any->public_id], $as), $key())->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['amount']]]);
        $this->callOperation('POST', $path, $this->shownTake($giver->public_id, ['itemPriceId' => $set->public_id, 'amount' => 900], $as), $key())->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['amount']]]);
        $this->callOperation('POST', $path, $this->shownTake($giver->public_id, ['itemPriceId' => $any->public_id, 'amount' => 0], $as), $key())->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['amount']]]);
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $giver->id)->count(), 'Nothing refused is raised.');

        $this->callOperation('POST', $path, $this->shownTake($giver->public_id, ['itemPriceId' => $any->public_id, 'amount' => 1234], $as), $key())->assertStatus(202)
            ->assertJsonPath('recurringItem', null)->assertJsonPath('charge.amount.amount', 1234);

        $line = $this->linesOf($this->stored(Invoice::class)->where('payer_person_id', $giver->id)->sole())[0];
        $this->assertSame([InvoiceLineType::Donation, $donation->public_id, 1234], [$line->type, $line->for_record, $line->amount]);
    }

    public function test_a_monthly_donation_is_charged_whole_on_the_day_and_then_on_that_day_each_month(): void
    {
        $giver = $this->nonmember();
        [, $as] = $this->signedIn(person: $giver);
        $monthly = $this->items->term($this->items->donation(), ItemPriceTerm::Monthly);
        $today = $this->fixture->day(0);
        $whole = new Term(new BillingDay($today), PlanTerm::Monthly, $today);

        $response = $this->callOperation('POST', '/api/v1/people/'.$giver->public_id.'/recurringItems/take', $this->shownTake($giver->public_id, ['itemPriceId' => $monthly->public_id, 'amount' => 700], [...$as, 'Idempotency-Key' => 'monthly-'.$this->unknownId()->value]), [...$as, 'Idempotency-Key' => 'monthly-'.$this->unknownId()->value])
            ->assertStatus(202)->assertJsonPath('charge.amount.amount', 700)->assertJsonPath('recurringItem.amount', ['amount' => 700, 'currency' => self::CURRENCY])
            ->assertJsonPath('recurringItem.item.donation', true)->assertJsonPath('recurringItem.term', 'monthly');
        $this->work();

        $holding = $this->stored(RecurringItem::class)->where('public_id', $response->json('recurringItem.id'))->sole();
        $this->assertSame([700, $today, $today], [$holding->amount, $holding->counted_from, $holding->started_on]);
        $period = $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->sole();
        $this->assertSame([$today, $whole->lastDay], [$period->starts_on, $period->ends_on], 'The first month is charged whole from the day it is given.');
        $this->assertSame(InvoiceLineType::Donation, $this->stored(InvoiceLine::class)->whereKey($period->invoice_line_id)->sole()->type);

        $next = MembershipDetails::addDays($whole->lastDay, 1);
        $this->assertTrue((new BillingDay($today))->isOn($next), 'It falls due again on the day it was given.');
        $dues = $this->app->make(RecurringItemDues::class);
        $this->assertNotContains($giver->public_id, $dues->listPayersDue($today, MembershipBiller::Here));
        $items = $dues->itemsDue($giver->public_id, $next, MembershipBiller::Here);
        $this->assertSame([[InvoiceLineType::Donation, $holding->public_id, 700, $next]], array_map(static fn (DueItem $item): array => [$item->type, $item->forId, $item->amount->amount, $item->term?->startsOn], $items));

        $this->travelTo(CarbonImmutable::parse($next.' 12:00:00', 'UTC'));
        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($giver, $next));
        $this->assertNotInstanceOf(Refusal::class, $run);
        $this->work();
        $this->assertSame([$next, (new Term(new BillingDay($today), PlanTerm::Monthly, $next))->lastDay], array_values((array) DB::table('recurring_item_periods')->where('recurring_item_id', $holding->id)->orderByDesc('ends_on')->first(['starts_on', 'ends_on'])), 'The second month is charged on the same day.');
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $giver->id)->where('amount', 700)->count());
    }

    public function test_a_monthly_donation_stopped_has_ended_at_once(): void
    {
        $giver = $this->nonmember();
        [, $as] = $this->signedIn(person: $giver);
        $taken = $this->given($giver, 500);
        $this->work();
        $path = '/api/v1/recurringItems/'.$this->holdingOf($taken)->public_id;
        $this->callOperation('GET', $path, headers: $as)->assertJsonPath('state', 'active');

        $this->callOperationFromRead('POST', $path.'/end', [], $as)->assertStatus(200)->assertJsonPath('state', 'ended')->assertJsonPath('nextDueOn', null);

        $this->assertSame([], $this->app->make(RecurringItemDues::class)->billedThings($giver->public_id, $this->fixture->day(0)), 'A stopped donation is billed no more.');
    }

    public function test_a_monthly_donation_unpaid_past_its_grace_has_expired_and_its_line_is_voided(): void
    {
        $giver = $this->nonmember();
        $taken = $this->given($giver, 500);
        $this->work();
        $holding = $this->holdingOf($taken);
        $view = $this->app->make(RecurringItemReader::class)->view($holding);
        $next = (string) $view->details->nextDueOn();
        $item = $this->app->make(RecurringItemDues::class)->itemsDue($giver->public_id, $next, MembershipBiller::Here)[0];
        $invoice = $this->ledger()->raise(new NewInvoice($giver, LedgerInvoiceType::Renewal, [new PricedLine($item)], $next));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $line = $this->linesOf($invoice)[0];

        $this->travelTo(CarbonImmutable::parse(MembershipDetails::addDays($next, $view->details->graceDays + 1).' 12:00:00', 'UTC'));
        $this->assertSame(RecurringItemState::Expired, $this->app->make(RecurringItemReader::class)->view($holding)->stateOn($this->fixture->day(0)));
        $this->actors->actingAs(FakeActorContext::job(VoidEndedTerms::key()), fn (): mixed => $this->app->call([new VoidEndedTerms, 'handle']));

        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->where('type', 'void')->count());
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing is owed for a donation that expired.');
    }

    public function test_a_lapsed_membership_stops_neither_a_tote_nor_a_donation(): void
    {
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->sole();
        $this->savedFake($lapsed, $this->plugin);
        $tote = $this->holdings->given($lapsed, $this->yearly($this->items->item(numbered: false)), $this->people->person());
        $donation = $this->holdingOf($this->given($lapsed, 500));
        $this->work();
        $reader = $this->app->make(RecurringItemReader::class);
        $dues = $this->app->make(RecurringItemDues::class);

        $toteDue = (string) $reader->view($tote)->details->nextDueOn();
        $donationDue = (string) $reader->view($donation)->details->nextDueOn();
        $this->assertSame([$tote->public_id], array_map(static fn (DueItem $item): string => $item->forId, $dues->itemsDue($lapsed->public_id, $toteDue, MembershipBiller::Here)));
        $this->assertSame([$donation->public_id], array_map(static fn (DueItem $item): string => $item->forId, $dues->itemsDue($lapsed->public_id, $donationDue, MembershipBiller::Here)));
    }

    public function test_a_recurring_item_answers_its_own_amount(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $item = $this->items->item(yearly: 3000, numbered: false);
        $tote = $this->holdings->taken($member, $this->yearly($item))->holding;
        $donation = $this->holdingOf($this->given($member, 450));
        $this->work();
        $this->assertNotNull($tote);

        $this->callOperation('GET', '/api/v1/recurringItems/'.$tote->public_id, headers: $as)->assertJsonPath('amount.amount', 3000)->assertJsonPath('item.donation', false)->assertJsonPath('item.id', $item->public_id);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['prices' => [['term' => 'yearly', 'price' => 3500]]], $admin)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/recurringItems/'.$tote->public_id, headers: $as)->assertJsonPath('amount.amount', 3000);
        $this->callOperation('GET', '/api/v1/recurringItems/'.$donation->public_id, headers: $as)->assertJsonPath('amount.amount', 450)->assertJsonPath('item.donation', true);
        $this->assertNull($this->stored(RecurringItem::class)->whereKey($tote->id)->value('amount'), 'An amount that is the price is not stored: the price taken off keeps it.');
    }

    public function test_an_admin_assigns_neither_a_donation_nor_a_price_paid_once(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn([Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);
        $donation = $this->items->donation(once: 500, monthly: 500, takenBy: ItemTakenBy::MembersInGoodStanding);
        $held = $this->stored(RecurringItem::class)->count();

        foreach ([ItemPriceTerm::Monthly, ItemPriceTerm::Once] as $term) {
            $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->items->term($donation, $term)->public_id], [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value]), [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value])
                ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['itemPriceId']]]);
        }

        $this->assertSame($held, $this->stored(RecurringItem::class)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
    }

    public function test_the_list_keeps_to_donations_or_to_the_items_that_are_none(): void
    {
        $donation = $this->items->donation();
        $tote = $this->items->item();
        $ids = function (string $query): array {
            $ids = [];
            $cursor = null;
            do {
                $page = $this->callOperation('GET', '/api/v1/items?limit=200'.$query.($cursor === null ? '' : '&cursor='.$cursor))->assertStatus(200);
                $ids = [...$ids, ...array_column((array) $page->json('items'), 'id')];
                $cursor = $page->json('nextCursor');
            } while (is_string($cursor));

            return $ids;
        };

        $this->assertContains($donation->public_id, $ids('&donation=true'));
        $this->assertNotContains($tote->public_id, $ids('&donation=true'));
        $this->assertContains($tote->public_id, $ids('&donation=false'));
        $this->assertNotContains($donation->public_id, $ids('&donation=false'));
        $this->assertContains($tote->public_id, $ids(''));
        $this->callOperation('GET', '/api/v1/items?donation=maybe')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['donation']]]);
    }

    /**
     * A person with a saved method and no membership.
     */
    private function nonmember(): Person
    {
        $person = $this->people->withSignIn();
        $this->savedFake($person, $this->plugin);

        return $person;
    }

    /**
     * A monthly donation of an amount the giver chose, given by a person to an item anyone may give to.
     *
     * @param  Person  $giver  Who gives it.
     * @param  int  $amount  The amount, in minor units.
     */
    private function given(Person $giver, int $amount): ItemTaken
    {
        $taken = $this->writer()->take(new ItemTake($giver, $term = $this->items->term($this->items->donation(), ItemPriceTerm::Monthly), $giver, RecurringItemFixture::shown($this->writer(), $giver, $term, amount: $amount), amount: $amount));
        $this->assertInstanceOf(ItemTaken::class, $taken);

        return $taken;
    }

    /**
     * The recurring item a take made.
     *
     * @param  ItemTaken  $taken  The take.
     */
    private function holdingOf(ItemTaken $taken): RecurringItem
    {
        $this->assertNotNull($taken->holding);

        return $taken->holding;
    }
}
