<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Enums\Purchases\PurchaseType;
use App\Http\Requests\Purchases\CancelPurchaseRequest;
use App\Http\Requests\Purchases\ClearPurchaseDiscountCodeRequest;
use App\Http\Requests\Purchases\ClearPurchaseDonationRequest;
use App\Http\Requests\Purchases\CompletePurchaseRequest;
use App\Http\Requests\Purchases\ReadPurchaseRequest;
use App\Http\Requests\Purchases\SetPurchaseDiscountCodeRequest;
use App\Http\Requests\Purchases\SetPurchaseDonationRequest;
use App\Http\Requests\Purchases\SignPurchaseAgreementRequest;
use App\Http\Requests\Purchases\StartPurchaseCheckoutRequest;
use App\Models\Purchases\Purchase;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Purchases\StartedPurchase;
use Database\Fixtures\PurchaseFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Checkouts\CheckoutsTestCase;
use Tests\Support\Purchases\ShownPurchaseTotal;
use Tests\Support\Purchases\TestPurchaseType;

/**
 * The base of the purchases part's tests, on the checkouts part's: real checkouts, charges, the ledger and the charge's
 * worker, the fake payment plugin over the fake company, and a test type of purchase added for seats at a session,
 * whose answers each test sets.
 */
abstract class PurchasesTestCase extends CheckoutsTestCase
{
    /** The part's form requests, forgotten after each call. */
    private const array FORM_REQUESTS = [ReadPurchaseRequest::class, SignPurchaseAgreementRequest::class, CompletePurchaseRequest::class, CancelPurchaseRequest::class, StartPurchaseCheckoutRequest::class, SetPurchaseDiscountCodeRequest::class, ClearPurchaseDiscountCodeRequest::class, SetPurchaseDonationRequest::class, ClearPurchaseDonationRequest::class];

    protected TestPurchaseType $type;

    protected PurchaseFixture $purchases;

    protected InstalledPlugin $plugin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->type = new TestPurchaseType($this->app->make(PersonRepository::class), $this->app->make(NamedLock::class));
        $types = new PurchaseTypes;
        $types->add(PurchaseType::SessionRegistration, fn (): TestPurchaseType => $this->type);
        $this->swap(PurchaseTypes::class, $types);
        $this->purchases = $this->app->make(PurchaseFixture::class);
        $this->plugin = $this->fakePlugin();
    }

    /**
     * Call an operation, forgetting the purchases part's form requests after it.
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
     * Read a purchase through the operation.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @return TestResponse<Response>
     */
    protected function read(StartedPurchase $started): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/purchases/'.$started->view->purchase->public_id.'?secret='.urlencode($started->secret));
    }

    /**
     * Start a checkout of a purchase through the operation, at the test's plugin.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @param  array<string, mixed>  $more  More of the body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    protected function startCheckout(StartedPurchase $started, array $more = [], array $headers = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/checkouts', ['secret' => $started->secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $started->view->purchase->public_id), ...$more], $headers);
    }

    /**
     * Start and complete a checkout of a purchase, as a payer's browser does, and work the charge.
     *
     * @param  StartedPurchase  $started  The purchase and its secret.
     * @param  string  $outcome  The outcome the fake's entry chooses.
     * @param  string  $refunds  How a refund of its charge ends at the company, as the fake's entry chooses.
     * @return array{0: string, 1: string} The checkout's id and secret.
     */
    protected function pay(StartedPurchase $started, string $outcome = 'succeeded', string $refunds = 'succeeded'): array
    {
        $begun = $this->startCheckout($started)->assertStatus(201);
        $id = (string) $begun->json('checkout.id');
        $secret = (string) $begun->json('secret');
        $this->complete($id, $secret, $outcome, ['refundOutcome' => $refunds])->assertStatus(202);
        $this->work();

        return [$id, $secret];
    }

    /**
     * A purchase as stored now.
     *
     * @param  StartedPurchase  $started  The purchase.
     */
    protected function stand(StartedPurchase $started): Purchase
    {
        $purchase = $this->stored(Purchase::class)->whereKey($started->view->purchase->id)->sole();
        $this->assertInstanceOf(Purchase::class, $purchase);

        return $purchase;
    }
}
