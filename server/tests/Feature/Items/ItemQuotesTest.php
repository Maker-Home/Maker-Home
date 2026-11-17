<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanTerm;
use App\Services\Items\ItemQuotes;
use App\Services\Items\Items;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Items\ItemChange;
use App\Support\Items\ItemPriceInput;
use App\Support\Memberships\Money;
use App\Support\Pricing\QuoteAsk;

/**
 * A term of an extra item as a thing anyone may ask the price of (docs/design.md SVC-1, SVC-3, PAY-17,
 * PAY-67): priced at the term's price for one term from the day asked, its line in the item's own tax
 * class where it has one, and nothing answered for what a member cannot take by themselves.
 */
final class ItemQuotesTest extends ItemsTestCase
{
    public function test_an_items_own_tax_class_reaches_its_quoted_line(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $this->pricing->taxClass(['Other tax' => 10000], [InvoiceLineType::ItemTerm]);
        $item = $this->items->item(yearly: 6000, taxClassKey: $class->key);
        $term = $this->items->term($item, PlanTerm::Yearly);

        $response = $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'itemTerm', 'thingId' => $term->public_id]);

        $response->assertStatus(200)->assertJsonPath('lines.0.type', 'itemTerm')->assertJsonPath('lines.0.forId', $term->public_id)
            ->assertJsonPath('lines.0.words', $item->name.', by the year')->assertJsonPath('lines.0.listPrice', ['amount' => 6000, 'currency' => 'USD'])
            ->assertJsonPath('lines.0.taxes', [['name' => 'Sales tax', 'rateMillionths' => 75000, 'amount' => ['amount' => 450, 'currency' => 'USD']]])
            ->assertJsonPath('total.amount', 6450);
    }

    public function test_an_item_with_no_class_of_its_own_is_taxed_in_the_class_of_its_type(): void
    {
        $this->pricing->taxClass(['Type tax' => 50000], [InvoiceLineType::ItemTerm]);
        $item = $this->items->item(yearly: 6000, monthly: 600);
        $term = $this->items->term($item, PlanTerm::Monthly);

        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'itemTerm', 'thingId' => $term->public_id])->assertStatus(200)
            ->assertJsonPath('lines.0.words', $item->name.', by the month')->assertJsonPath('lines.0.taxes.0.name', 'Type tax')->assertJsonPath('total.amount', 630);
    }

    public function test_a_term_is_priced_for_one_term_from_the_day_asked(): void
    {
        $item = $this->items->item(yearly: 6000, monthly: 600);
        $term = $this->items->term($item, PlanTerm::Monthly);

        $day = $this->fixture->day(3);
        $month = new Term(new BillingDay($day), PlanTerm::Monthly, $day);

        $due = $this->app->make(ItemQuotes::class)->dueItem(new QuoteAsk($term->public_id, null, $day));

        $this->assertNotNull($due);
        $this->assertSame([InvoiceLineType::ItemTerm, 600, $day, $month->lastDay, null], [$due->type, $due->amount->amount, $due->term?->startsOn, $due->term?->endsOn, $due->taxClassKey]);
        $this->assertGreaterThan($this->fixture->day(29), $month->lastDay);
        $this->assertNull($this->app->make(ItemQuotes::class)->dueItem(new QuoteAsk($term->public_id, new Money(600, 'USD'), $day)), 'A service\'s price is never chosen.');
    }

    public function test_what_a_member_cannot_take_by_themselves_is_not_priced(): void
    {
        $items = $this->app->make(Items::class);
        $assigned = $this->items->item(takenBy: ItemTakenBy::AdminsAssign);
        $withdrawn = $this->items->item();
        $items->change($withdrawn, new ItemChange(offered: false));
        $takenOff = $this->items->item(monthly: 600);
        $monthly = $this->items->term($takenOff, PlanTerm::Monthly);
        $items->change($takenOff, new ItemChange(terms: [new ItemPriceInput(ItemPriceTerm::Yearly, 6000)]));

        foreach ([$this->items->term($assigned, PlanTerm::Yearly)->public_id, $this->items->term($withdrawn, PlanTerm::Yearly)->public_id, $monthly->public_id, $withdrawn->public_id] as $thingId) {
            $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'itemTerm', 'thingId' => $thingId])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        }
        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'itemTerm', 'thingId' => $this->items->term($takenOff, PlanTerm::Yearly)->public_id])->assertStatus(200);
    }

    public function test_a_price_paid_once_of_an_item_that_is_no_donation_is_quoted_with_its_tax(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        $item = $this->items->soldOnce(once: 2500, monthly: 300, taxClassKey: $class->key);
        $once = $this->items->term($item, ItemPriceTerm::Once);

        $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => 'fee', 'thingId' => $once->public_id])->assertStatus(200)
            ->assertJsonPath('lines.0.type', 'fee')->assertJsonPath('lines.0.forId', $once->public_id)->assertJsonPath('lines.0.words', $item->name)
            ->assertJsonPath('lines.0.listPrice', ['amount' => 2500, 'currency' => 'USD'])
            ->assertJsonPath('lines.0.taxes', [['name' => 'Sales tax', 'rateMillionths' => 75000, 'amount' => ['amount' => 188, 'currency' => 'USD']]])
            ->assertJsonPath('total.amount', 2688);
        $monthly = $this->items->term($item, ItemPriceTerm::Monthly);
        $donation = $this->items->term($this->items->donation(once: 500), ItemPriceTerm::Once);
        foreach ([[$monthly->public_id, 'fee'], [$once->public_id, 'itemTerm'], [$donation->public_id, 'fee']] as [$thingId, $type]) {
            $this->callOperation('POST', '/api/v1/priceQuotes', ['type' => $type, 'thingId' => $thingId])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        }
    }
}
