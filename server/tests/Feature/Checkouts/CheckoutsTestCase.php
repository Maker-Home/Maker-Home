<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Recovery\RecoveryCause;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Requests\Checkouts\CompleteCheckoutRequest;
use App\Http\Requests\Checkouts\ReadCheckoutRequest;
use App\Http\Requests\Checkouts\RetryCheckoutRequest;
use App\Http\Requests\Checkouts\SaveMethodCheckoutRequest;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Recovery\RecoveryCase;
use App\Services\Checkouts\CheckoutOutcomes;
use App\Services\Ledger\LedgerReader;
use App\Services\Recovery\RecoveryReader;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use Database\Fixtures\CheckoutFixture;
use Illuminate\Support\Facades\DB;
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
     * @param  array<string, string>  $headers  Headers to send, such as the idempotency key of a press.
     * @return TestResponse<Response>
     */
    protected function complete(string $checkoutId, string $secret, string $outcome = 'succeeded', array $more = [], array $headers = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$checkoutId.'/complete', ['secret' => $secret, 'entry' => $this->entryOf($checkoutId, $outcome, $more)], $headers);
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

    /**
     * A case opened for every unpaid line of an invoice, as the follow-up of a failed charge opens one.
     *
     * @param  Invoice  $invoice  The invoice whose lines were not paid.
     * @param  ?Charge  $charge  The charge that failed; null for a payer with no saved method.
     */
    protected function openCase(Invoice $invoice, ?Charge $charge): RecoveryCase
    {
        $ledger = $this->app->make(LedgerReader::class);
        $lines = $ledger->linesOf($invoice);
        $cause = $charge?->failure_reason === null ? RecoveryCause::NoSavedMethod : RecoveryCause::ofFailure($charge->failure_reason);
        $opening = new OpenRecoveryCaseRequest($lines[0]->type, $lines[0]->for_record, $ledger->view($invoice)->payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $lines), $cause, $charge?->public_id);
        $caseId = DB::transaction(fn (): string|Refusal => $this->app->make(RecoveryCaseRepository::class)->open($opening));
        $this->assertIsString($caseId);
        $case = $this->app->make(RecoveryReader::class)->find($caseId);
        $this->assertInstanceOf(RecoveryCase::class, $case);

        return $case;
    }

    /**
     * The headers of a case's pay link's token, exchanged through the operation.
     *
     * @param  RecoveryCase  $case  The case the link pays.
     * @return array<string, string>
     */
    protected function linkToken(RecoveryCase $case): array
    {
        $secret = $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::PayOverdue, $case->public_id);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }
        $response = $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }
}
