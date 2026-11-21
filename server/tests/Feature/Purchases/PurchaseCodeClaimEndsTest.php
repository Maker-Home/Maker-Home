<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\PricingFixture;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The use of a discount code a purchase's checkout claims when it is begun (docs/design.md PAY-17, PAY-2),
 * the clock stopped: it is held only as long as that checkout can still be paid, and is free again for
 * another buyer, once, at each way the checkout or its purchase ends unpaid: the checkout running out at
 * the payment company, its charge declined, the code replaced or taken off, the purchase canceled, and the
 * purchase expiring. A second checkout of the same purchase holds the one use, a declined one tried again
 * claims it afresh or is refused where it went to another buyer, and a purchase paid keeps it.
 */
final class PurchaseCodeClaimEndsTest extends PurchasesTestCase
{
    private PricingFixture $pricing;

    private DiscountCode $code;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $table = $this->app->make(TaxTable::class);
        foreach (InvoiceLineType::cases() as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
        $this->code = $this->pricing->shareCode(usesAllowed: 1);
    }

    public function test_a_checkout_that_runs_out_at_the_payment_company_frees_the_use_before_its_purchase_ends(): void
    {
        $this->company->checkoutsExpireAt = CarbonImmutable::now()->addMinute();
        $first = $this->withCode();
        $this->startCheckout($first, ['expectedTotal' => $this->total(750)])->assertStatus(201);
        $this->assertHeld();

        $this->travel(61)->seconds();
        $this->company->checkoutsExpireAt = null;

        $this->assertFreeForAnother();
    }

    public function test_a_declined_charge_frees_the_use_and_its_checkout_tried_again_is_refused_once_another_buyer_took_it(): void
    {
        $first = $this->withCode();
        [$checkoutId, $secret] = $this->pay($first, 'declined');
        $this->assertSame(0, $this->uses(), 'The declined charge freed the use.');

        $this->assertFreeForAnother();
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$checkoutId.'/retries', ['secret' => $secret])->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
        $this->assertSame(1, $this->uses(), 'The other buyer alone holds it.');
    }

    public function test_a_declined_checkout_tried_again_while_the_use_is_free_claims_it_again(): void
    {
        $first = $this->withCode();
        [$checkoutId, $secret] = $this->pay($first, 'declined');
        $this->assertSame(0, $this->uses());

        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$checkoutId.'/retries', ['secret' => $secret])->assertStatus(200)->assertJsonPath('state', 'open');

        $this->assertHeld();
        $this->assertSame(1, $this->stored(DiscountRedemption::class)->where('discount_code_id', $this->code->id)->count(), 'The same claim counts again.');
    }

    public function test_a_second_checkout_of_the_same_purchase_holds_the_one_use(): void
    {
        $first = $this->withCode();
        $this->startCheckout($first, ['expectedTotal' => $this->total(750)])->assertStatus(201);
        $this->startCheckout($first, ['expectedTotal' => $this->total(750)])->assertStatus(201);

        $this->assertHeld();
        $this->assertSame(1, $this->stored(DiscountRedemption::class)->where('discount_code_id', $this->code->id)->count(), 'One claim for the purchase.');
    }

    public function test_the_code_taken_off_or_replaced_frees_the_use_once(): void
    {
        $first = $this->withCode();
        $this->startCheckout($first, ['expectedTotal' => $this->total(750)])->assertStatus(201);
        $this->clearCode($first)->assertStatus(200)->assertJsonPath('discountCodeApplied', false);
        $released = $this->claimOf($first)->released_at;
        $this->assertNotNull($released);
        $this->travel(5)->seconds();
        $this->clearCode($first)->assertStatus(200);
        $this->assertEquals($released, $this->claimOf($first)->released_at, 'A second release changes nothing.');
        $this->assertFreeForAnother();

        $other = $this->pricing->shareCode(usesAllowed: 1);
        $third = $this->purchases->made([1000]);
        $this->setCode($third, $other->code)->assertStatus(200);
        $this->startCheckout($third, ['expectedTotal' => $this->total(750)])->assertStatus(201);
        $this->setCode($third, $this->pricing->shareCode()->code)->assertStatus(200);
        $this->assertSame(0, $this->app->make(DiscountRedemptions::class)->uses([$other])[$other->id], 'The code replaced is freed.');
    }

    public function test_a_purchase_canceled_frees_the_use_once(): void
    {
        $first = $this->withCode();
        $this->startCheckout($first, ['expectedTotal' => $this->total(750)])->assertStatus(201);
        $this->cancel($first)->assertStatus(200)->assertJsonPath('state', 'canceled');
        $this->assertSame(0, $this->uses());
        $this->cancel($first)->assertStatus(200);
        $this->assertSame(0, $this->uses(), 'A second cancel changes nothing.');

        $this->assertFreeForAnother();
    }

    public function test_a_purchase_that_expires_frees_the_use_of_a_checkout_that_never_runs_out(): void
    {
        $first = $this->withCode();
        $this->startCheckout($first, ['expectedTotal' => $this->total(750)])->assertStatus(201);
        $this->travel(PurchaseFixture::SECONDS - 1)->seconds();
        $this->assertHeld();

        $this->travel(2)->seconds();

        $this->assertFreeForAnother();
    }

    public function test_a_purchase_paid_keeps_its_use(): void
    {
        $first = $this->withCode();
        $this->pay($first);
        $this->travel(PurchaseFixture::SECONDS + 1)->seconds();

        $this->assertSame(1, $this->uses());
        $second = $this->purchases->made([1000]);
        $this->setCode($second, $this->code->code)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
    }

    /**
     * A purchase of 10.00 with the code kept, a quarter off.
     */
    private function withCode(): StartedPurchase
    {
        $started = $this->purchases->made([1000]);
        $this->setCode($started, $this->code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 750);

        return $started;
    }

    /**
     * That the code's one use is held: another buyer is refused it.
     */
    private function assertHeld(): void
    {
        $this->assertSame(1, $this->uses());
        $other = $this->purchases->made([1000]);
        $this->setCode($other, $this->code->code)->assertStatus(422)->assertJsonPath('error.code', 'codeRefused');
    }

    /**
     * That the code's use is free again: another buyer applies it and begins a checkout at its price,
     * which then holds the one use.
     */
    private function assertFreeForAnother(): void
    {
        $this->assertSame(0, $this->uses(), 'The use is free.');
        $other = $this->purchases->made([1000]);
        $this->setCode($other, $this->code->code)->assertStatus(200)->assertJsonPath('discountCodeApplied', true);
        $this->startCheckout($other, ['expectedTotal' => $this->total(750)])->assertStatus(201)->assertJsonPath('checkout.amount.amount', 750);
        $this->assertSame(1, $this->uses());
    }

    /**
     * How many uses of the code count now.
     */
    private function uses(): int
    {
        return $this->app->make(DiscountRedemptions::class)->uses([$this->code])[$this->code->id];
    }

    /**
     * The claim a purchase made of the code.
     *
     * @param  StartedPurchase  $started  The purchase.
     */
    private function claimOf(StartedPurchase $started): DiscountRedemption
    {
        $claim = $this->stored(DiscountRedemption::class)->where('discount_code_id', $this->code->id)->where('order_reference', $started->view->purchase->public_id)->sole();
        $this->assertInstanceOf(DiscountRedemption::class, $claim);

        return $claim;
    }

    /**
     * An amount in the test's currency, as `expectedTotal` carries it.
     *
     * @param  int  $amount  The amount, in minor units.
     * @return array{amount: int, currency: string}
     */
    private function total(int $amount): array
    {
        return ['amount' => $amount, 'currency' => self::CURRENCY];
    }

    /**
     * Keep a code with a purchase through the operation.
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
     * Take the code off a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @return TestResponse<Response>
     */
    private function clearCode(StartedPurchase $started): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/purchases/'.$started->view->purchase->public_id.'/discountCode?secret='.urlencode($started->secret));
    }

    /**
     * Cancel a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @return TestResponse<Response>
     */
    private function cancel(StartedPurchase $started): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/cancellation', ['secret' => $started->secret]);
    }
}
