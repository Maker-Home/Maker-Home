<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsRemovalState;
use App\Models\Payments\Charge;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Services\Payments\PaymentMethods;
use App\Support\Checkouts\StartedCheckout;
use Tests\Support\TableText;

/**
 * A card the payment company saved at a checkout that is refused here (docs/design.md PAY-9, PAY-16): the
 * plugin is asked to remove that token, whether the checkout paid an invoice or only saved a card, the
 * payment is kept, and the token is kept for its removal only encrypted, never as written.
 */
final class UnsavedMethodRemovalTest extends CheckoutsTestCase
{
    public function test_a_paid_checkout_whose_card_is_refused_here_has_the_plugin_remove_that_token(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $started = $this->checkouts->invoiceCheckout($this->ledgerRows->invoice($payer, [1100]), $plugin, CheckoutMethodSaving::Save);
        $this->savedFake($payer, $plugin);
        $kept = $this->app->make(PaymentMethods::class)->savedFor($payer);
        $this->assertInstanceOf(PaymentMethod::class, $kept);

        $this->checkouts->completed($started, $this->entryOf($started->view->checkout->public_id));
        $this->work();
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->chargeOf($started)->state, 'The payment is kept.');
        $this->assertSame($kept->id, $this->app->make(PaymentMethods::class)->savedFor($payer)?->id, 'The card saved before stays the saved one.');
        $token = $this->enteredToken($started);
        $this->assertArrayNotHasKey($token, $this->provider->methods, 'The plugin was asked to remove the card it saved.');
        $removal = $this->stored(MethodRemoval::class)->where('plugin_id', $plugin->recordId)->whereNull('payment_method_id')->orderByDesc('id')->first();
        $this->assertInstanceOf(MethodRemoval::class, $removal);
        $this->assertSame(PaymentsRemovalState::Done, $removal->state);
        $this->assertNotNull($removal->encrypted_token);
        $this->assertTrue(TableText::anyHolds(['method_removals'], $removal->public_id), 'The search reads the removals.');
        $this->assertFalse(TableText::anyHolds(['method_removals', 'audit_entries'], $token), 'The token is kept only encrypted, and in no audit entry.');
    }

    public function test_a_checkout_that_only_saves_a_card_refused_here_has_the_plugin_remove_that_token(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $started = $this->checkouts->methodCheckout($payer, $plugin, CheckoutMethodSaving::Save);
        $this->savedFake($payer, $plugin);

        $this->checkouts->completed($started, $this->entryOf($started->view->checkout->public_id));
        $this->work();
        $this->work();

        $this->assertArrayNotHasKey($this->enteredToken($started), $this->provider->methods);
    }

    /**
     * The token the fake company saves for a checkout's entry that succeeded.
     *
     * @param  StartedCheckout  $started  The checkout.
     */
    private function enteredToken(StartedCheckout $started): string
    {
        return 'fake-pm-succeeded-'.hash('crc32b', $this->checkoutOf($started->view->checkout->public_id)->charge_reference);
    }

    /**
     * The charge a checkout ordered.
     *
     * @param  StartedCheckout  $started  The checkout.
     */
    private function chargeOf(StartedCheckout $started): Charge
    {
        return $this->stored(Charge::class)->where('public_id', $this->checkoutOf($started->view->checkout->public_id)->charge_reference)->sole();
    }
}
