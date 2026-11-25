<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Enums\Payments\PaymentsChargeOrigin;
use App\Http\Requests\Checkouts\CompleteCheckoutRequest;
use App\Http\Requests\Checkouts\ReadCheckoutRequest;
use App\Http\Requests\Checkouts\RetryCheckoutRequest;
use App\Http\Requests\Checkouts\SaveMethodCheckoutRequest;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Services\Checkouts\CheckoutOutcomes;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\ChargeFollowUps;
use Database\Fixtures\CheckoutFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Payments\PaymentsTestCase;
use Tests\Support\CheckoutGuard\GuardWindows;
use Tests\Support\Integrations\FakePaymentPlugin;

/**
 * The base of the checkouts part's tests, on the payments part's: real people, callers and permission
 * function, real ledger rows and charges, and the fake payment plugin over the fake company, whose entry
 * chooses each outcome. The checkout guard is the real one, open until a test pauses it: each test stands
 * in a window of the guard's of its own ({@see GuardWindows}), its clock stopped there before anything is
 * made, so what other tests of the run declined never closes public checkout to it.
 */
abstract class CheckoutsTestCase extends PaymentsTestCase
{
    /** The part's form requests, forgotten after each call. */
    private const array FORM_REQUESTS = [StartCheckoutRequest::class, CompleteCheckoutRequest::class, ReadCheckoutRequest::class, RetryCheckoutRequest::class, SaveMethodCheckoutRequest::class];

    protected CheckoutFixture $checkouts;

    #[\Override]
    protected function setUp(): void
    {
        $this->travelTo(GuardWindows::next());
        parent::setUp();
        // The payments part's base sets every part's follow-up of a charge aside; this one puts the
        // checkout's back, the one under test.
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Checkout, function (Charge $charge): void {
            $this->app->make(CheckoutOutcomes::class)->charged($charge);
        });
        $this->checkouts = $this->app->make(CheckoutFixture::class);
    }

    /**
     * Call an operation, forgetting the checkouts part's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Start a checkout of an invoice through the operation.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  array<string, string>  $headers  Who calls.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function start(Invoice $invoice, InstalledPlugin $plugin, array $headers, array $more = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/checkouts', ['invoiceIds' => [$invoice->public_id], 'pluginId' => $plugin->id->value, ...$more], $headers);
    }

    /**
     * Complete a checkout through the operation, as a payer's browser does.
     *
     * @param  string  $checkoutId  The checkout's id.
     * @param  string  $secret  Its secret.
     * @param  string  $outcome  The outcome the fake's entry chooses.
     * @param  array<string, mixed>  $more  More of the entry.
     * @return TestResponse<Response>
     */
    protected function complete(string $checkoutId, string $secret, string $outcome = 'succeeded', array $more = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$checkoutId.'/complete', ['secret' => $secret, 'entry' => $this->entryOf($checkoutId, $outcome, $more)]);
    }

    /**
     * What the fake plugin's own script hands back for a checkout: its id there, and the outcome chosen.
     *
     * @param  string  $checkoutId  The checkout's id.
     * @param  string  $outcome  The outcome the entry chooses.
     * @param  array<string, mixed>  $more  More of the entry.
     * @return array<string, mixed>
     */
    protected function entryOf(string $checkoutId, string $outcome = 'succeeded', array $more = []): array
    {
        $checkout = $this->checkoutOf($checkoutId);

        return ['checkout' => FakePaymentPlugin::checkoutId($checkout->charge_reference), 'testOutcome' => $outcome, ...$more];
    }

    /**
     * A checkout as stored, by its id.
     *
     * @param  string  $checkoutId  Its id.
     */
    protected function checkoutOf(string $checkoutId): Checkout
    {
        $checkout = $this->stored(Checkout::class)->where('public_id', $checkoutId)->sole();
        $this->assertInstanceOf(Checkout::class, $checkout);

        return $checkout;
    }
}
