<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Purchases\PurchaseState;
use App\Models\Checkouts\Checkout;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Models\Purchases\PurchaseLine;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\PricingQuotes;
use App\Services\Pricing\TaxTable;
use App\Services\Purchases\Purchases;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PricedLine;
use App\Support\Pricing\DiscountCodeChange;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Seams\FakeDonationOffers;

/**
 * A purchase's checkout is begun only for the total its caller was shown, and a discount code that no longer
 * holds is left out wherever the purchase is priced (docs/design.md PAY-2, PAY-16, PAY-17, PAY-18), the clock
 * stopped. A start sends `expectedTotal`, the total the purchase's read gave, and where the checkout would be
 * for another amount it is refused `priceChanged` with that total, and nothing is written or claimed. A code
 * that ended, or whose last use another order took, after it was applied reads as not applied, the price
 * without it; the checkout at that price goes through and drops the code, and a donation set or cleared
 * takes it off, so nobody is sent round the same refusal. A purchase a whole-price code made free is then
 * one to pay. A read of a purchase with a code costs at most one quote more.
 */
final class PurchaseShownTotalTest extends PurchasesTestCase
{
    private PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->app->instance(DonationOffers::class, new FakeDonationOffers(self::CURRENCY));
        // The totals here are untaxed, and the table of which class each type of line is in is shared by
        // the run, so every type is put in no class, whatever an earlier test put it in.
        $table = $this->app->make(TaxTable::class);
        foreach (InvoiceLineType::cases() as $type) {
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, null, null));
        }
    }

    public function test_a_donation_set_in_a_second_tab_after_the_page_was_drawn_is_refused_with_the_new_total_and_nothing_is_written(): void
    {
        $started = $this->purchases->made([2000]);
        $drawn = $this->read($started)->assertStatus(200)->json('price.total');
        $this->setDonation($started, 500)->assertStatus(200)->assertJsonPath('price.total.amount', 2500);
        $key = ['Idempotency-Key' => 'pay-'.$this->unknownId()->value];
        $before = $this->written($started);

        $this->startCheckout($started, ['expectedTotal' => $drawn], $key)->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')
            ->assertJsonPath('error.total.amount', 2500)->assertJsonPath('error.total.currency', self::CURRENCY)
            ->assertJsonPath('error.message', 'This costs $25.00. Check the amount and try again.');
        $this->assertSame($before, $this->written($started), 'Nothing is written.');

        $this->startCheckout($started, ['expectedTotal' => $this->total(2500)], $key)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 2500);
        $this->assertSame(1, $this->stored(Checkout::class)->where('purchase_id', $started->view->purchase->id)->count());
    }

    public function test_a_code_ended_after_it_was_applied_reads_as_not_applied_and_the_checkout_at_that_total_drops_it(): void
    {
        $code = $this->pricing->shareCode();
        $started = $this->purchases->made([2000]);
        $this->setCode($started, $code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 1500);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(DiscountCodes::class)->change($code, new DiscountCodeChange([], endsNow: true)));

        $this->read($started)->assertStatus(200)->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 2000)
            ->assertJsonPath('price.lines.0.adjustments', []);
        $this->assertSame([$code->id, 1500], [$this->stand($started)->discount_code_id, $this->stand($started)->total_amount], 'A read writes nothing.');
        $before = $this->written($started);

        $this->startCheckout($started, ['expectedTotal' => $this->total(1500)])->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 2000);
        $this->assertSame($before, $this->written($started), 'Nothing is written, and the code is not dropped.');

        $this->startCheckout($started, ['expectedTotal' => $this->total(2000)])->assertStatus(201)->assertJsonPath('checkout.amount.amount', 2000);
        $this->assertSame([null, 2000], [$this->stand($started)->discount_code_id, $this->stand($started)->total_amount], 'The purchase holds no code now.');
        $this->assertSame(0, $this->claimsOf($code));
        $this->read($started)->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 2000);
    }

    public function test_a_code_whose_last_use_another_order_took_reads_as_not_applied_and_the_checkout_at_that_total_goes_through(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $first = $this->purchases->made([1000]);
        $second = $this->purchases->made([1000]);
        $this->setCode($first, $code->code)->assertStatus(200);
        $this->setCode($second, $code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 750);

        $this->startCheckout($first, ['expectedTotal' => $this->total(750)])->assertStatus(201);
        $this->assertSame(1, $this->claimsOf($code), 'Beginning the checkout claims the use while the purchase is open.');

        $this->read($second)->assertStatus(200)->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 1000);
        $before = $this->written($second);
        $this->startCheckout($second, ['expectedTotal' => $this->total(750)])->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 1000);
        $this->assertSame($before, $this->written($second), 'Nothing is written.');

        $this->startCheckout($second, ['expectedTotal' => $this->total(1000)])->assertStatus(201)->assertJsonPath('checkout.amount.amount', 1000);
        $this->assertNull($this->stand($second)->discount_code_id);
        $this->assertSame(1, $this->claimsOf($code), 'The first purchase alone holds the use.');
    }

    public function test_a_purchase_made_free_by_a_whole_price_code_that_ran_out_is_refused_as_one_to_pay(): void
    {
        $code = $this->pricing->shareCode(shareOffMillionths: 1000000);
        $started = $this->purchases->made([1000]);
        $this->setCode($started, $code->code)->assertStatus(200)->assertJsonPath('price.total.amount', 0);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(DiscountCodes::class)->change($code, new DiscountCodeChange([], endsNow: true)));

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/completion', ['secret' => $started->secret])
            ->assertStatus(409)->assertJsonPath('error.code', 'paymentNeeded');
        $purchase = $this->stand($started);
        $this->assertSame([$code->id, 0, null], [$purchase->discount_code_id, $purchase->total_amount, $purchase->completed_at], 'Nothing is written.');
        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->read($started)->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 1000);
    }

    public function test_a_donation_set_or_cleared_with_a_code_that_no_longer_holds_takes_the_code_off(): void
    {
        $code = $this->pricing->shareCode();
        $started = $this->purchases->made([2000]);
        $this->setCode($started, $code->code)->assertStatus(200);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(DiscountCodes::class)->change($code, new DiscountCodeChange([], endsNow: true)));

        $this->setDonation($started, 500)->assertStatus(200)->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 2500);
        $this->assertNull($this->stand($started)->discount_code_id);

        $other = $this->purchases->made([2000]);
        $live = $this->pricing->shareCode();
        $this->setCode($other, $live->code)->assertStatus(200);
        $this->setDonation($other, 500)->assertStatus(200);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(DiscountCodes::class)->change($live, new DiscountCodeChange([], endsNow: true)));
        $this->clearDonation($other)->assertStatus(200)->assertJsonPath('discountCodeApplied', false)->assertJsonPath('price.total.amount', 2000);
        $this->assertNull($this->stand($other)->discount_code_id);
    }

    public function test_a_start_without_the_total_or_with_one_not_of_its_form_is_malformed_and_writes_nothing(): void
    {
        $started = $this->purchases->made([1200]);
        $path = '/api/v1/purchases/'.$started->view->purchase->public_id.'/checkouts';
        $body = ['secret' => $started->secret, 'pluginId' => $this->plugin->id->value];

        $this->callOperationFromRead('POST', $path, $body)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['expectedTotal']]]);
        $this->callOperationFromRead('POST', $path, [...$body, 'expectedTotal' => ['amount' => '1200', 'currency' => self::CURRENCY]])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', $path, [...$body, 'expectedTotal' => ['amount' => 1200, 'currency' => 'usd']])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertSame(0, $this->stored(Checkout::class)->where('purchase_id', $started->view->purchase->id)->count());
    }

    public function test_a_read_of_a_purchase_whose_code_no_longer_holds_costs_at_most_one_quote_more(): void
    {
        $quotes = new class($this->app->make(PricingQuotes::class)) implements PriceQuotes
        {
            public int $quoted = 0;

            /**
             * @param  PriceQuotes  $inner  The quote it counts.
             */
            public function __construct(private readonly PriceQuotes $inner) {}

            /**
             * Price, counting the quote.
             *
             * @param  PriceRequest  $request  What to price.
             * @return list<PricedLine>|Refusal
             */
            #[\Override]
            public function quote(PriceRequest $request): array|Refusal
            {
                $this->quoted++;

                return $this->inner->quote($request);
            }
        };
        // Counted from before the first call: a route keeps the controller it made first, and a write reads its purchase.
        $this->app->instance(PriceQuotes::class, $quotes);
        $this->app->forgetInstance(Purchases::class);
        $code = $this->pricing->shareCode();
        $live = $this->purchases->made([2000]);
        $dead = $this->purchases->made([2000]);
        $this->setCode($live, $code->code)->assertStatus(200);
        $ending = $this->pricing->shareCode();
        $this->setCode($dead, $ending->code)->assertStatus(200);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(DiscountCodes::class)->change($ending, new DiscountCodeChange([], endsNow: true)));
        $quotes->quoted = 0;

        $withLive = $this->statementsOf(fn (): TestResponse => $this->read($live)->assertStatus(200)->assertJsonPath('discountCodeApplied', true));
        $this->assertSame(0, $quotes->quoted, 'A code that holds is answered as kept.');
        $withDead = $this->statementsOf(fn (): TestResponse => $this->read($dead)->assertStatus(200)->assertJsonPath('discountCodeApplied', false));
        $this->assertSame(1, $quotes->quoted, 'One quote prices it without the code.');
        $items = array_map(static fn (PricedLine $line): DueItem => $line->item, $this->app->make(Purchases::class)->linesOf($dead->view->purchase));
        $quote = $this->statementsOf(fn (): mixed => $this->app->make(PricingQuotes::class)->quote(new PriceRequest($items, $this->app->make(MembershipDays::class)->today(), null)));
        $this->assertLessThanOrEqual($withLive + $quote, $withDead, 'The read of a code that no longer holds costs one quote more than one that holds.');
    }

    /**
     * How many statements a call sends to the database.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    }

    /**
     * What a refused call must leave as it was: the purchase's total, code and lines, its checkouts, and the
     * claims its order made.
     *
     * @param  StartedPurchase  $started  The purchase.
     * @return array<string, mixed>
     */
    private function written(StartedPurchase $started): array
    {
        $purchase = $this->stand($started);

        return [
            'total' => $purchase->total_amount,
            'code' => $purchase->discount_code_id,
            'lines' => $this->stored(PurchaseLine::class)->where('purchase_id', $purchase->id)->orderBy('position')->get(['list_amount', 'adjustments'])->toArray(),
            'checkouts' => $this->stored(Checkout::class)->where('purchase_id', $purchase->id)->count(),
            'claims' => $this->stored(DiscountRedemption::class)->where('order_reference', $purchase->public_id)->whereNull('released_at')->count(),
        ];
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
     * Add a donation to a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @param  int  $amount  The amount, in minor units.
     * @return TestResponse<Response>
     */
    private function setDonation(StartedPurchase $started, int $amount): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$started->view->purchase->public_id.'/donation', ['secret' => $started->secret, 'itemPriceId' => FakeDonationOffers::PRICE_ID, 'amount' => ['amount' => $amount, 'currency' => self::CURRENCY]]);
    }

    /**
     * Take the donation off a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @return TestResponse<Response>
     */
    private function clearDonation(StartedPurchase $started): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/purchases/'.$started->view->purchase->public_id.'/donation?secret='.urlencode($started->secret));
    }

    /**
     * How many claims of a code stand, released ones left out.
     *
     * @param  DiscountCode  $code  The code.
     */
    private function claimsOf(DiscountCode $code): int
    {
        return $this->stored(DiscountRedemption::class)->where('discount_code_id', $code->id)->whereNull('released_at')->count();
    }
}
