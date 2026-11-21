<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Items\Item;
use App\Services\Pricing\PricingQuotes;
use Database\Fixtures\PricingFixture;

/**
 * A discount code keeps an item's tax (docs/design.md PAY-67, POR-20): a purchase of an item sold once is
 * priced with its tax, and setting a code and clearing it prices the line again in the class it was first
 * priced in, through the real tax table, for an item in a taxed class of its own and for one that names
 * none, whose line is in the class of an item's term.
 */
final class ItemPurchaseCodeTaxTest extends ItemPurchasesTestCase
{
    private PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
    }

    public function test_an_item_in_a_taxed_class_of_its_own_keeps_its_tax_when_a_code_is_set_and_cleared(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 70000]);

        $this->assertTaxKept($this->items->soldOnce(once: 2000, takenBy: ItemTakenBy::Anyone, taxClassKey: $class->key));
    }

    public function test_an_item_that_names_no_class_keeps_the_tax_of_an_item_s_term_when_a_code_is_set_and_cleared(): void
    {
        $this->pricing->taxClass(['Sales tax' => 70000], [InvoiceLineType::ItemTerm]);

        $this->assertTaxKept($this->items->soldOnce(once: 2000, takenBy: ItemTakenBy::Anyone));
    }

    /**
     * Start a visitor's purchase of an item sold once at 2000, taxed at seven percent, set a general code
     * that takes a quarter off, clear it, and hold that the tax is charged each time.
     *
     * @param  Item  $item  The item.
     */
    private function assertTaxKept(Item $item): void
    {
        $started = $this->buy($item, $this->visitor(['itemPriceId' => $this->priceId($item, ItemPriceTerm::Once)]))->assertStatus(201)
            ->assertJsonPath('purchase.price.total.amount', 2140);
        $id = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        $code = $this->pricing->shareCode();

        $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$id.'/discountCode', ['secret' => $secret, 'code' => $code->code])->assertStatus(200)
            ->assertJsonPath('discountCodeApplied', true)->assertJsonPath('price.total.amount', 1605);
        $this->callOperationFromRead('DELETE', '/api/v1/purchases/'.$id.'/discountCode?secret='.urlencode($secret))->assertStatus(200)
            ->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 2140);
    }
}
