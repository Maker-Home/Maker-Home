<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Payments\Charge;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Ledger\PaidLineHandlers;
use Database\Fixtures\ItemFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * A visitor's joining and a visitor's recurring item purchase with one new address, paid at once
 * (docs/design.md MEM-4, SVC-8): both give the address a sign-in, so they share one lock and one check.
 * Whichever is completed first is charged; the other is refused `paymentUnderWay` with nothing charged, and
 * once the first is placed and its address on file, `accountExists`, so no second record is left with a
 * renewing card and no sign-in.
 */
final class JoinAndRecurringItemTest extends JoiningTestCase
{
    public function test_a_joining_completed_first_holds_the_recurring_item_purchase_of_its_address(): void
    {
        [$join, $joinSecret, $item, $itemSecret] = $this->both();
        $joinBegun = $this->begin($join, $joinSecret)->assertStatus(201);
        $itemBegun = $this->begin($item, $itemSecret)->assertStatus(201);
        $charges = $this->stored(Charge::class)->count();

        $this->complete((string) $joinBegun->json('checkout.id'), (string) $joinBegun->json('secret'))->assertStatus(202);
        $this->complete((string) $itemBegun->json('checkout.id'), (string) $itemBegun->json('secret'))->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->work();

        $this->assertSame($charges + 1, $this->stored(Charge::class)->count(), 'Only the joining is charged.');
        $this->assertNotNull($this->purchase($join)->completed_at);
        $this->begin($item, $itemSecret)->assertStatus(409)->assertJsonPath('error.code', 'accountExists');
        $this->assertNull($this->purchase($item)->buyer_person_id, 'Nobody is made for the item.');
    }

    public function test_a_recurring_item_purchase_completed_first_holds_the_joining_of_its_address(): void
    {
        [$join, $joinSecret, $item, $itemSecret] = $this->both();
        $joinBegun = $this->begin($join, $joinSecret)->assertStatus(201);
        $itemBegun = $this->begin($item, $itemSecret)->assertStatus(201);
        $charges = $this->stored(Charge::class)->count();

        $this->complete((string) $itemBegun->json('checkout.id'), (string) $itemBegun->json('secret'))->assertStatus(202);
        $this->complete((string) $joinBegun->json('checkout.id'), (string) $joinBegun->json('secret'))->assertStatus(409)
            ->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', 'Another joining with these details is being paid now. Wait for it to finish.');
        $this->work();

        $this->assertSame($charges + 1, $this->stored(Charge::class)->count(), 'Only the item is charged.');
        $this->assertNotNull($this->purchase($item)->completed_at);
        $this->begin($join, $joinSecret)->assertStatus(409)->assertJsonPath('error.code', 'accountExists');
        $this->assertNull($this->purchase($join)->buyer_person_id, 'Nobody is made for the joining.');
    }

    /**
     * A joining, its agreements signed, and a monthly donation, started by a visitor with one new address.
     *
     * @return array{0: string, 1: string, 2: string, 3: string} The joining's id and secret, the item purchase's id and secret.
     */
    private function both(): array
    {
        foreach ([InvoiceLineType::ItemTerm, InvoiceLineType::Donation] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        }
        $items = $this->app->make(ItemFixture::class);
        $donation = $items->donation(once: null, monthly: 700);
        $body = $this->visitor();
        [$join, $joinSecret] = $this->joined($this->fixture->plan(), $body);
        $this->signAll($join, $joinSecret);
        $started = $this->callOperation('POST', '/api/v1/items/'.$donation->public_id.'/purchases', ['name' => 'Sample Joiner', 'email' => $body['email'], 'itemPriceId' => $items->term($donation, ItemPriceTerm::Monthly)->public_id])->assertStatus(201);

        return [$join, $joinSecret, (string) $started->json('purchase.id'), (string) $started->json('secret')];
    }

    /**
     * Begin a checkout of a purchase, as the payer's browser does.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @return TestResponse<Response>
     */
    private function begin(string $purchaseId, string $secret): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)], ['Idempotency-Key' => 'pay-'.bin2hex(random_bytes(6))]);
    }
}
