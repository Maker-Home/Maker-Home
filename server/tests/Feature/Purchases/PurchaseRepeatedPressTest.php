<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Purchases\PurchaseState;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Services\Purchases\Purchases;

/**
 * A buyer's second press under another idempotency key (docs/design.md PAY-2, API-4): a browser that never
 * got the first answer sends the same act again under a key the server has not seen. A second start of
 * the purchase's checkout begins a second checkout, which charges nothing by itself; completing the first
 * again answers it as it stands, and completing the second is refused while the first's charge is under
 * way and once the purchase is paid, saying it is paid. The purchase is charged once and placed once.
 */
final class PurchaseRepeatedPressTest extends PurchasesTestCase
{
    public function test_a_purchase_pressed_again_under_other_keys_is_charged_once(): void
    {
        $started = $this->purchases->made([1500]);
        $first = $this->startCheckout($started, [], ['Idempotency-Key' => 'first-start-press-001'])->assertStatus(201);
        $second = $this->startCheckout($started, [], ['Idempotency-Key' => 'second-start-press-02'])->assertStatus(201);
        $firstId = (string) $first->json('checkout.id');
        $secondId = (string) $second->json('checkout.id');
        $this->assertNotSame($firstId, $secondId);

        $this->complete($firstId, (string) $first->json('secret'), 'succeeded', [], ['Idempotency-Key' => 'first-pay-press-0001'])->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->complete($firstId, (string) $first->json('secret'), 'succeeded', [], ['Idempotency-Key' => 'first-pay-press-0002'])->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->complete($secondId, (string) $second->json('secret'), 'succeeded', [], ['Idempotency-Key' => 'second-pay-press-001'])->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->work();
        $this->complete($firstId, (string) $first->json('secret'), 'succeeded', [], ['Idempotency-Key' => 'first-pay-press-0003'])->assertStatus(202)->assertJsonPath('state', 'succeeded');
        $this->complete($secondId, (string) $second->json('secret'), 'succeeded', [], ['Idempotency-Key' => 'second-pay-press-002'])->assertStatus(409)->assertJsonPath('error.code', 'purchaseExpired')
            ->assertJsonPath('error.message', "You've paid for this already, so there's nothing more to pay.");

        $references = [$this->checkoutOf($firstId)->charge_reference, $this->checkoutOf($secondId)->charge_reference];
        $this->assertSame(1, $this->stored(Charge::class)->whereIn('public_id', $references)->count());
        $this->assertSame([1, 0], [$this->provider->taken[$references[0]] ?? 0, $this->provider->taken[$references[1]] ?? 0], 'The company took money once.');
        $this->assertSame(1, $this->stored(Payment::class)->whereIn('reference', $references)->count());
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertSame(1, $this->type->places, 'It is placed once.');
    }
}
