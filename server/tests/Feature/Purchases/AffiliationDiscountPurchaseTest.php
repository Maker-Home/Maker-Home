<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Services\People\Affiliations;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Purchases\PurchasePrices;
use App\Services\Purchases\Purchases;
use App\Support\ActedBy;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A purchase by a holder of an affiliation (docs/design.md PAY-17, MEM-23): the discount that applies by itself
 * prices the buyer's lines when the purchase opens; a typed code that takes less leaves that price and is
 * not claimed when the checkout begins, and one that takes more applies and is; a held claim is released
 * once the discount that applies by itself takes more; and an affiliation ended before the charge prices the kept
 * lines again, so the checkout is refused with the new total, `priceChanged`, and nothing is charged at the
 * old one. A buyer who is not on record holds nothing.
 */
final class AffiliationDiscountPurchaseTest extends PurchasesTestCase
{
    private PricingFixture $pricing;

    private AffiliationType $affiliationType;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        // What opens and reads a purchase prices it by the price quote of the server too.
        foreach ([Purchases::class, PurchasePrices::class, PurchaseFixture::class] as $prices) {
            $this->app->forgetInstance($prices);
        }
        $this->purchases = $this->app->make(PurchaseFixture::class);
        // The totals here are untaxed, and the table of which class each type of line is in is shared by
        // the run, so every type is put in no class, whatever an earlier test put it in.
        $table = $this->app->make(TaxTable::class);
        foreach (InvoiceLineType::cases() as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
        $this->affiliationType = $this->pricing->affiliationType();
        $this->pricing->affiliationDiscount($this->affiliationType, 200000);
    }

    public function test_a_holders_purchase_opens_at_the_holders_price_and_a_visitors_at_the_list_price(): void
    {
        $holder = $this->holder();

        $this->read($this->purchases->made([2000], $holder))->assertStatus(200)->assertJsonPath('price.total.amount', 1600)
            ->assertJsonPath('price.lines.0.adjustments.0.reason', 'Student price');
        $this->read($this->purchases->made([2000]))->assertStatus(200)->assertJsonPath('price.total.amount', 2000);
    }

    public function test_a_smaller_code_leaves_the_holders_price_unclaimed_and_a_bigger_one_applies_and_is_claimed(): void
    {
        $holder = $this->holder();
        $smaller = $this->pricing->shareCode(100000);
        $bigger = $this->pricing->shareCode(500000);
        $first = $this->purchases->made([2000], $holder);
        $second = $this->purchases->made([2000], $holder);

        $this->setCode($first, $smaller->code)->assertStatus(200)->assertJsonPath('price.total.amount', 1600)->assertJsonPath('discountCodeApplied', false);
        $this->startCheckout($first)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 1600);
        $this->setCode($second, $bigger->code)->assertStatus(200)->assertJsonPath('price.total.amount', 1000)->assertJsonPath('discountCodeApplied', true);
        $this->startCheckout($second)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 1000);

        $this->assertSame([0, 1], [$this->claimsOf($smaller), $this->claimsOf($bigger)]);
    }

    public function test_a_held_claim_is_released_once_the_discount_that_applies_by_itself_takes_more(): void
    {
        $buyer = $this->people->person();
        $code = $this->pricing->shareCode(100000);
        $started = $this->purchases->made([2000], $buyer);
        $this->setCode($started, $code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 1800);
        $this->startCheckout($started)->assertStatus(201);
        $this->assertSame(1, $this->claimsOf($code));

        $this->pricing->recordAffiliation($buyer, $this->affiliationType, $this->people->person());
        $this->setCode($started, $code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 1600);
        $this->startCheckout($started)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 1600);

        $this->assertSame(0, $this->claimsOf($code));
    }

    public function test_an_affiliation_ended_before_the_charge_prices_the_kept_lines_again_and_the_checkout_is_refused_with_the_new_total(): void
    {
        $recorder = $this->people->person();
        $buyer = $this->people->person();
        $affiliation = $this->pricing->recordAffiliation($buyer, $this->affiliationType, $recorder);
        $started = $this->purchases->made([2000], $buyer);
        $shown = ['amount' => 1600, 'currency' => self::CURRENCY];

        $this->app->make(Affiliations::class)->end($affiliation, 'No longer enrolled', ActedBy::person($recorder));

        $this->read($started)->assertStatus(200)->assertJsonPath('price.total.amount', 2000);
        $this->startCheckout($started, ['expectedTotal' => $shown])->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 2000);
        $this->startCheckout($started, ['expectedTotal' => ['amount' => 2000, 'currency' => self::CURRENCY]])->assertStatus(201)->assertJsonPath('checkout.amount.amount', 2000);
        $this->assertSame(2000, $this->stand($started)->total_amount, 'The kept lines are priced again before anything is charged.');
    }

    /**
     * A person on record who holds the affiliation.
     */
    private function holder(): Person
    {
        $holder = $this->people->person();
        $this->pricing->recordAffiliation($holder, $this->affiliationType, $this->people->person());

        return $holder;
    }

    /**
     * Set a code on a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @param  string  $code  The code as typed.
     * @return TestResponse<Response>
     */
    private function setCode(StartedPurchase $started, string $code): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$started->view->purchase->public_id.'/discountCode', ['secret' => $started->secret, 'code' => $code]);
    }

    /**
     * How many claims of a code are not released.
     *
     * @param  DiscountCode  $code  The code.
     */
    private function claimsOf(DiscountCode $code): int
    {
        return $this->stored(DiscountRedemption::class)->where('discount_code_id', $code->id)->whereNull('released_at')->count();
    }
}
