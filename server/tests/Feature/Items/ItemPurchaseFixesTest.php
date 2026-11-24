<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Items\DonationReceipts;
use App\Services\Items\DonationStopLinks;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemReader;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Items\ItemPurchaseSettings;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * What a review of an item bought with a card entered found (docs/design.md PAY-18, POR-20, SEC-32): a
 * donation's price taken off keeps each donor at what they gave, and a purchase opened at it is refused at
 * payment; an item taken off offer is charged nothing;
 * a receipt states what was paid and none goes for nothing; the stop link keeps nothing outside a request;
 * a buyer with a saved method keeps it; a yearly donation's receipt carries the stop link; a payment reported twice makes one
 * of each; the stop link reaches no other donation of the same donor; and an expired purchase makes nothing.
 */
final class ItemPurchaseFixesTest extends ItemPurchasesTestCase
{
    public function test_a_donation_s_price_taken_off_keeps_each_donor_at_what_they_gave_and_they_can_still_stop_it(): void
    {
        $donation = $this->items->donation(once: null, monthly: 500);
        $donor = $this->people->withSignIn();
        $this->savedFake($donor, $this->plugin);
        [, $as] = $this->signedIn(person: $donor);
        $monthly = $this->items->term($donation, ItemPriceTerm::Monthly);
        $taken = $this->callOperation('POST', '/api/v1/people/'.$donor->public_id.'/recurringItems/take', $this->shownTake($donor->public_id, ['itemPriceId' => $monthly->public_id], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]), [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();
        $holdingId = (string) $taken->json('recurringItem.id');
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]);
        [$purchaseId, $secret] = $this->bought($donation, $body);

        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$donation->public_id, ['prices' => [['term' => 'once', 'price' => null], ['term' => 'monthly', 'price' => null]]], $admin)->assertStatus(200)
            ->assertJsonPath('prices.1.price.amount', 500)->assertJsonPath('prices.1.offered', false)->assertJsonPath('prices.2.price', null)->assertJsonPath('prices.2.offered', true);
        $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'itemNotOffered');

        $this->callOperation('GET', '/api/v1/recurringItems/'.$holdingId, headers: $as)->assertStatus(200)->assertJsonPath('amount.amount', 500);
        $holding = $this->stored(RecurringItem::class)->where('public_id', $holdingId)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->assertNull($holding->amount, 'The donor stands at the price taken off, whose amount is kept.');
        $next = (string) $this->app->make(RecurringItemReader::class)->view($holding)->facts->nextDueOn();
        $due = $this->app->make(RecurringItemDues::class)->itemsDue($donor->public_id, $next, MembershipBiller::Here);
        $this->assertSame([[InvoiceLineType::Donation, $holdingId, 500]], array_map(static fn (DueItem $item): array => [$item->type, $item->forId, $item->amount->amount], $due));
        $this->travelTo(CarbonImmutable::parse($next.' 12:00:00', 'UTC'));
        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($donor, $next));
        $this->assertNotInstanceOf(Refusal::class, $run);
        $this->work();
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $donor->id)->where('amount', 500)->count(), 'The billing run raises its line at 500.');

        // A month on, the token signed in at the start has lapsed: the donor signs in again to stop it.
        [, $as] = $this->signedIn(person: $donor);
        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holdingId.'/end', [], $as)->assertStatus(200)->assertJsonPath('state', 'ended');
    }

    public function test_an_item_with_three_one_time_amounts_is_bought_at_each_and_a_price_taken_off_is_refused(): void
    {
        $donation = $this->items->donation(once: 100);
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $set = $this->callOperationFromRead('PATCH', '/api/v1/items/'.$donation->public_id, ['prices' => [['term' => 'once', 'price' => 100], ['term' => 'once', 'price' => 150], ['term' => 'once', 'price' => 200], ['term' => 'monthly', 'price' => null]]], $admin)->assertStatus(200);
        $once = [];
        foreach ((array) $set->json('prices') as $price) {
            if (is_array($price) && $price['term'] === 'once' && $price['offered'] === true) {
                $once[(int) $price['price']['amount']] = (string) $price['id'];
            }
        }
        ksort($once);
        $this->assertSame([100, 150, 200], array_keys($once));
        foreach ($once as $amount => $priceId) {
            $this->buy($donation, $this->visitor(['itemPriceId' => $priceId]))->assertStatus(201)->assertJsonPath('purchase.price.total.amount', $amount);
        }
        $once = array_values($once);

        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$donation->public_id, ['prices' => [['term' => 'once', 'price' => 100], ['term' => 'once', 'price' => 150], ['term' => 'monthly', 'price' => null]]], $admin)->assertStatus(200);
        $before = DB::table('purchases')->count();
        $this->buy($donation, $this->visitor(['itemPriceId' => $once[2]]))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['itemPriceId']]]);
        $this->assertSame($before, DB::table('purchases')->count(), 'A price taken off opens nothing.');
        $this->buy($donation, $this->visitor(['itemPriceId' => $once[1]]))->assertStatus(201)->assertJsonPath('purchase.price.total.amount', 150);
    }

    public function test_an_item_taken_off_offer_after_its_purchase_was_opened_is_charged_nothing(): void
    {
        $donation = $this->items->donation(once: 500);
        [$purchaseId, $secret] = $this->bought($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once)]));
        DB::transaction(static function () use ($donation): void {
            $donation->offered = false;
            $donation->save();
        });
        $charges = $this->stored(Charge::class)->count();

        $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'itemNotOffered');
        $this->assertSame($charges, $this->stored(Charge::class)->count());
    }

    public function test_a_receipt_states_what_was_paid_and_none_goes_for_a_gift_waived(): void
    {
        $donation = $this->items->donation(once: null);
        $giver = $this->people->withSignIn();
        $invoice = $this->ledger()->raise(new NewInvoice($giver, LedgerInvoiceType::ByHand, [new PricedLine(new DueItem(InvoiceLineType::Donation, $donation->public_id, 'A gift', new Money(900, self::CURRENCY)))], $this->fixture->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $line = $this->linesOf($invoice)[0];
        DB::transaction(fn (): mixed => $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Waive, 900, 'Given back by hand.', ActedBy::system()));

        $this->assertFalse($this->app->make(DonationReceipts::class)->send($line->public_id, $this->fixture->day(0)), 'Nothing was paid, so nothing is said received.');
        $this->assertSame([], $this->runReceipts());

        [$purchaseId, $secret] = $this->bought($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Once), 'amount' => 1200]));
        $this->payFor($purchaseId, $secret);
        $this->assertSame('$12.00', $this->runReceipts()[0]->parameters['amount']);
    }

    public function test_the_stop_link_keeps_no_answer_outside_a_request(): void
    {
        $donation = $this->items->donation(once: null, monthly: 600);
        [$purchaseId, $secret] = $this->bought($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]));
        $this->payFor($purchaseId, $secret);
        $holding = $this->stored(RecurringItem::class)->where('item_id', $donation->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $links = $this->app->make(DonationStopLinks::class);
        $worker = new Request;

        $this->assertTrue($links->standsFor($holding->public_id, $worker));
        DB::transaction(static function () use ($holding): void {
            $holding->ending_asked_at = CarbonImmutable::now();
            $holding->save();
        });
        $this->assertFalse($links->standsFor($holding->public_id, $worker), 'A worker, outside a request, keeps no answer.');
    }

    public function test_a_buyer_with_a_saved_method_keeps_it_and_the_purchase_says_no_card_is_saved(): void
    {
        $donation = $this->items->donation(once: null, monthly: 400);
        $buyer = $this->people->withSignIn();
        $saved = $this->savedFake($buyer, $this->plugin);
        [, $as] = $this->signedIn(person: $buyer);

        $started = $this->buy($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)], $as)->assertStatus(201)->assertJsonPath('purchase.savesMethod', false);
        $this->payFor((string) $started->json('purchase.id'), (string) $started->json('secret'));

        $this->assertSame($saved->id, $this->app->make(PaymentMethods::class)->savedFor($buyer)?->id, 'The saved method stays.');
        $this->assertSame(1, $this->stored(RecurringItem::class)->where('holder_person_id', $buyer->id)->count());
    }

    public function test_a_yearly_donation_s_receipt_carries_the_link_in_its_own_term_s_words_and_the_link_stops_it(): void
    {
        $yearly = $this->items->donation(once: 500);
        DB::transaction(static function () use ($yearly): void {
            (new ItemPrice(['item_id' => $yearly->id, 'term' => ItemPriceTerm::Yearly, 'price_amount' => 6000, 'price_currency' => self::CURRENCY, 'offered' => true]))->save();
        });
        [$purchaseId, $secret] = $this->bought($yearly, $this->visitor(['itemPriceId' => $this->priceId($yearly, ItemPriceTerm::Yearly)]));
        $this->payFor($purchaseId, $secret);
        $holding = $this->stored(RecurringItem::class)->where('item_id', $yearly->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);

        $receipts = $this->runReceipts();
        $this->assertCount(1, $receipts);
        $stop = $receipts[0]->secrets[DonationReceipts::STOP];
        $this->assertStringStartsWith(DonationReceipts::STOP_WORDS['yearly'].' '.self::FRONTEND.DonationStopLinks::PATH.'?secret=', $stop);
        $token = $this->exchanged(rawurldecode(substr($stop, strpos($stop, 'secret=') + 7)));
        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$holding->public_id.'/end', headers: $token)->assertStatus(200)->assertJsonPath('state', 'ended');
        $this->assertFalse($this->app->make(DonationStopLinks::class)->stands($holding->public_id));
    }

    public function test_a_payment_reported_twice_makes_one_recurring_item_and_one_saved_card(): void
    {
        $donation = $this->items->donation(once: null, monthly: 800);
        [$purchaseId, $secret] = $this->bought($donation, $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]));
        $begun = $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);
        [$checkoutId, $checkoutSecret] = [(string) $begun->json('checkout.id'), (string) $begun->json('secret')];

        $this->complete($checkoutId, $checkoutSecret)->assertStatus(202);
        $this->work();
        $this->complete($checkoutId, $checkoutSecret);
        $this->work();

        $buyer = $this->purchase($purchaseId)->buyer_person_id;
        $this->assertSame(1, $this->stored(RecurringItem::class)->where('holder_person_id', $buyer)->count());
        $this->assertSame(1, $this->stored(PaymentMethod::class)->where('person_id', $buyer)->count());
        $this->assertCount(1, $this->runReceipts());
    }

    public function test_the_stop_link_reaches_no_other_donation_of_the_same_donor(): void
    {
        $donor = $this->people->withSignIn();
        [, $as] = $this->signedIn(person: $donor);
        $first = $this->giveMonthly($this->items->donation(once: null, monthly: 300), $as);
        $second = $this->giveMonthly($this->items->donation(once: null, monthly: 700), $as);
        $receipts = $this->runReceipts();
        $this->assertCount(2, $receipts);
        $stop = $receipts[0]->secrets[DonationReceipts::STOP];
        $token = $this->exchanged(rawurldecode(substr($stop, strpos($stop, 'secret=') + 7)));

        $this->callOperation('GET', '/api/v1/recurringItems/'.$first->public_id, headers: $token)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/recurringItems/'.$second->public_id, headers: $token)->assertStatus(404);
        $this->callOperationFromRead('POST', '/api/v1/recurringItems/'.$second->public_id.'/end', headers: $token)->assertStatus(404);
        $this->assertNull($second->fresh()?->ending_asked_at, 'The donor\'s other donation runs on.');
    }

    public function test_an_expired_purchase_leaves_no_person_and_no_recurring_item(): void
    {
        $donation = $this->items->donation(once: null, monthly: 900);
        $body = $this->visitor(['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)]);
        [$purchaseId, $secret] = $this->bought($donation, $body);

        $this->travelTo(CarbonImmutable::now()->addSeconds(ItemPurchaseSettings::DEFAULT_PURCHASE_SECONDS + 60));
        $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired');
        $this->callOperation('GET', '/api/v1/purchases/'.$purchaseId.'?secret='.urlencode($secret))->assertJsonPath('state', 'expired');

        $this->assertSame(0, $this->stored(ContactPoint::class)->whereRaw('lower(value) = lower(?)', [$body['email']])->count(), 'No person is made.');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('item_id', $donation->id)->count());
        $this->assertNull($this->purchase($purchaseId)->buyer_person_id);
    }

    /**
     * A monthly donation the signed-in donor gives through a purchase, paid.
     *
     * @param  Item  $donation  The donation.
     * @param  array<string, string>  $as  The donor's headers.
     */
    private function giveMonthly(Item $donation, array $as): RecurringItem
    {
        [$purchaseId, $secret] = $this->bought($donation, ['itemPriceId' => $this->priceId($donation, ItemPriceTerm::Monthly)], $as);
        $this->payFor($purchaseId, $secret);
        $holding = $this->stored(RecurringItem::class)->where('item_id', $donation->id)->sole();
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->assertInstanceOf(Person::class, $this->stored(Person::class)->whereKey($holding->holder_person_id)->first());

        return $holding;
    }
}
