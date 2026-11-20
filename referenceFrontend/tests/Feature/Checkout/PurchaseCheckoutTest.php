<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\KeptCheckout;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The checkout page serving a purchase's checkout (docs/design.md PAY-2; App\Services\Checkout\PurchaseCheckouts),
 * with the client faked: paid, the browser goes straight back to the purchase's page, which says what was
 * bought; dropped, the page offers the way back; refused because of where the purchase stands, it says
 * what to do next beside the way back. A checkout of invoices paid is still drawn paid on the page.
 */
final class PurchaseCheckoutTest extends CheckoutTestCase
{
    /** The purchase's own page, which the checkout comes back to. */
    private const string BACK_TO = '/join/purchases/aPurchaseOfTheTestsX01';

    /**
     * Keep a purchase's checkout, as a page that starts one keeps it.
     */
    private function keepPurchaseCheckout(): void
    {
        $kept = new KeptCheckout($this->checkoutId, self::SECRET, null, null, self::BACK_TO, 'Back to joining');
        $this->withSession([CheckoutSessions::SESSION => [$this->checkoutId => $kept->toArray()]]);
    }

    /**
     * A purchase's checkout, as readCheckout answers it.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private function purchaseCheckout(string $state): array
    {
        return ['etag' => '"r474deacb3ec33a6a1cedc0c0e1e6f4c5"', ...$this->checkout($state, null, null, true), 'purpose' => 'purchase', 'purchaseId' => A::id('purchase')];
    }

    public function test_a_purchases_checkout_paid_goes_straight_back_to_the_purchases_page(): void
    {
        $this->keepPurchaseCheckout();
        $this->api->answer('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->purchaseCheckout('succeeded'));

        $this->get('/checkout/'.$this->checkoutId)->assertStatus(303)->assertRedirect(self::BACK_TO);
    }

    public function test_a_checkout_of_invoices_paid_is_still_drawn_paid(): void
    {
        $this->keepPurchaseCheckout();
        $this->api->answer('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->checkout('succeeded'));

        $this->get('/checkout/'.$this->checkoutId)->assertOk()->assertSee('Paid. Thank you.');
    }

    public function test_a_purchases_checkout_dropped_offers_the_way_back_to_the_purchase(): void
    {
        $this->keepPurchaseCheckout();
        $this->api->answer('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->purchaseCheckout('dropped'));

        $this->get('/checkout/'.$this->checkoutId)->assertOk()->assertSeeInOrder(['nothing was charged', 'href="'.self::BACK_TO.'"', 'Back to joining'], false);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'run out' => ['purchaseExpired', 409, 'Go back to start again.'],
            'an agreement unsigned' => ['agreementNeeded', 422, 'Go back to read and sign it, then pay.'],
            'an account on file' => ['accountExists', 409, 'Sign in, then join as yourself from your home page.'],
            'being paid already' => ['paymentUnderWay', 409, 'Do not pay again.'],
            'a discount code no longer held' => ['codeRefused', 422, 'Go back and remove the discount code, then pay.'],
            'what it costs changed' => ['nothingOwed', 409, 'Go back to see what it costs now, then pay.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_purchases_checkout_refused_says_what_to_do_next_beside_the_way_back(string $code, int $status, string $next): void
    {
        $this->keepPurchaseCheckout();
        $this->api->answer('POST', '/api/v1/checkouts/'.$this->checkoutId.'/completions', $status, A::refusal($code, 'The server\'s own sentence.'));
        $this->api->answer('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->purchaseCheckout('open'));

        $this->post('/checkout/'.$this->checkoutId.'/completions', ['entry' => '{"testOutcome":"succeeded"}', 'idempotencyKey' => str_repeat('ab', 16)])->assertStatus(303);

        $this->get('/checkout/'.$this->checkoutId)->assertOk()->assertSeeInOrder(['The server&#039;s own sentence.', $next, 'href="'.self::BACK_TO.'"', 'Back to joining'], false);
    }

    public function test_a_refusal_of_a_checkout_of_invoices_adds_nothing(): void
    {
        $this->keepPurchaseCheckout();
        $this->api->answer('POST', '/api/v1/checkouts/'.$this->checkoutId.'/completions', 409, A::refusal('purchaseExpired', 'The server\'s own sentence.'));
        $this->api->answer('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->checkout('open'));

        $this->post('/checkout/'.$this->checkoutId.'/completions', ['entry' => '{"testOutcome":"succeeded"}', 'idempotencyKey' => str_repeat('ab', 16)]);

        $this->get('/checkout/'.$this->checkoutId)->assertOk()->assertDontSee('data-testid="checkoutPurchaseNext"', false);
    }
}
