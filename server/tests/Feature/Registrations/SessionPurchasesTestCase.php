<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Http\Requests\Checkouts\CompleteCheckoutRequest;
use App\Http\Requests\Checkouts\RetryCheckoutRequest;
use App\Http\Requests\Purchases\CompletePurchaseRequest;
use App\Http\Requests\Purchases\ReadPurchaseRequest;
use App\Http\Requests\Purchases\SignPurchaseAgreementRequest;
use App\Http\Requests\Purchases\StartPurchaseCheckoutRequest;
use App\Http\Requests\SessionPurchases\StartSessionPurchaseRequest;
use App\Jobs\Registrations\SendSessionPurchaseConfirmation;
use App\Models\Checkouts\Checkout;
use App\Models\Payments\Charge;
use App\Models\Purchases\Purchase;
use App\Models\Sessions\Session;
use App\Services\Checkouts\CheckoutOutcomes;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Sessions\PricingLevelInput;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CheckoutGuard\GuardWindows;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * The base of the tests of seats bought as a purchase (docs/design.md EVT-4, EVT-6, R524): the
 * registrations' base, whose notifier keeps what it is handed, with the checkout's follow-up of a charge
 * put back so a purchase's charge places it, and the frontend's address the links open. Each test's
 * day is one of its own ({@see GuardWindows}), so what other tests of the run declined never closes
 * public checkout to it.
 */
abstract class SessionPurchasesTestCase extends RegistrationsTestCase
{
    /** The frontend's address the links of a confirmation open. */
    protected const string FRONTEND = 'https://members.example.org';

    /** The form requests the operations under test bind, forgotten after each call. */
    private const array FORM_REQUESTS = [StartSessionPurchaseRequest::class, ReadPurchaseRequest::class, SignPurchaseAgreementRequest::class, CompletePurchaseRequest::class, StartPurchaseCheckoutRequest::class, CompleteCheckoutRequest::class, RetryCheckoutRequest::class];

    #[\Override]
    protected function setUp(): void
    {
        $this->travelTo(GuardWindows::next());
        parent::setUp();
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Checkout, function (Charge $charge): void {
            $this->app->make(CheckoutOutcomes::class)->charged($charge);
        });
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
    }

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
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
     * A session made through the part, for everyone unless an audience is given, published, starting ten days from now.
     *
     * @param  int  $seats  Its seats.
     * @param  int  $nonmember  The nonmember's price, in minor units.
     * @param  int  $member  The member's price.
     * @param  ?int  $materials  The materials fee; null for none.
     * @param  bool  $agreementsAsked  Whether it asks the agreements of its place.
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  Its age lines.
     * @param  ProgramAudience  $audience  Who can come.
     */
    protected function openClass(int $seats = 3, int $nonmember = 4000, int $member = 2500, ?int $materials = null, bool $agreementsAsked = false, array $lines = [], ProgramAudience $audience = ProgramAudience::Everyone): Session
    {
        return $this->programmedSession('Sample class for anyone '.$this->unknownId()->value, [new PricingLevelInput(null, null, null, $this->money($member), $this->money($nonmember), $materials === null ? null : $this->money($materials), null)], $seats, $audience, $agreementsAsked, $lines, $this->at(10));
    }

    /**
     * A published session for everyone with several pricing levels (EVT-43), ten days from now, made through
     * the events part.
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: ?int, 4?: ?int}>  $levels  Each level's name, member's price, nonmember's price and materials fee, in minor units, and its number where it has one.
     * @param  int  $seats  Its seats, where no level has a number: one with a number limits its seats by its levels alone.
     */
    protected function leveledSession(array $levels, int $seats = 10): Session
    {
        $limited = array_filter($levels, static fn (array $level): bool => ($level[4] ?? null) !== null) !== [];

        return $this->programmedSession('Sample kit class', array_map(fn (array $level): PricingLevelInput => new PricingLevelInput(null, $level[0], null, $this->money($level[1]), $this->money($level[2]), $level[3] === null ? null : $this->money($level[3]), $level[4] ?? null), $levels), $limited ? null : $seats, ProgramAudience::Everyone, false, [], $this->at(10));
    }

    /**
     * The public ids of the pricing levels a session coming offers, its program's, by name.
     *
     * @param  Session  $session  The session.
     * @return array<string, string>
     */
    protected function levelIds(Session $session): array
    {
        return DB::table('pricing_levels')->where('program_id', $session->program_id)->whereNull('retired_at')->pluck('public_id', 'name')->all();
    }

    /**
     * Buy seats at a session through the operation.
     *
     * @param  Session  $session  The session.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Who calls; nobody signed in where none.
     * @return TestResponse<Response>
     */
    protected function buy(Session $session, array $body, array $headers = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/purchases', $body, [...$headers, 'Idempotency-Key' => 'buy-'.$this->unknownId()->value]);
    }

    /**
     * A nonmember's body: a name and an email of the test's own.
     *
     * @param  array<string, mixed>  $more  More of the body.
     * @return array<string, mixed>
     */
    protected function nonmember(array $more = []): array
    {
        $tail = bin2hex(random_bytes(4));

        return ['name' => "Sample Buyer {$tail}", 'email' => "buyer-{$tail}@example.org", ...$more];
    }

    /**
     * Pay a purchase as a payer's browser does, at the test's plugin, and work the charge.
     *
     * @param  string  $purchaseId  The purchase's id.
     * @param  string  $secret  Its secret.
     * @param  string  $outcome  The outcome the fake's entry chooses.
     * @param  array<string, string>  $headers  Who calls.
     * @return array{0: string, 1: string} The checkout's id and secret.
     */
    protected function pay(string $purchaseId, string $secret, string $outcome = 'succeeded', array $headers = []): array
    {
        $begun = $this->callOperationFromRead('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)], [...$headers, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);
        $id = (string) $begun->json('checkout.id');
        $checkoutSecret = (string) $begun->json('secret');
        $this->completeCheckout($id, $checkoutSecret, $outcome)->assertStatus(202);
        $this->work();

        return [$id, $checkoutSecret];
    }

    /**
     * Complete a checkout through the operation, as a payer's browser does.
     *
     * @param  string  $checkoutId  The checkout's id.
     * @param  string  $secret  Its secret.
     * @param  string  $outcome  The outcome the fake's entry chooses.
     * @return TestResponse<Response>
     */
    protected function completeCheckout(string $checkoutId, string $secret, string $outcome = 'succeeded'): TestResponse
    {
        $checkout = $this->stored(Checkout::class)->where('public_id', $checkoutId)->sole();
        $this->assertInstanceOf(Checkout::class, $checkout);

        return $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$checkoutId.'/complete', ['secret' => $secret, 'entry' => ['checkout' => FakePaymentPlugin::checkoutId($checkout->charge_reference), 'testOutcome' => $outcome]]);
    }

    /**
     * A purchase as stored, by its id.
     *
     * @param  string  $purchaseId  Its id.
     */
    protected function purchase(string $purchaseId): Purchase
    {
        $purchase = $this->stored(Purchase::class)->where('public_id', $purchaseId)->sole();
        $this->assertInstanceOf(Purchase::class, $purchase);

        return $purchase;
    }

    /**
     * Run each confirmation of seats pushed for a purchase, as a worker would, and take it off the queue.
     *
     * @param  string  $purchaseId  The purchase's id.
     * @return int How many were run.
     */
    protected function runConfirmations(string $purchaseId): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%'.$purchaseId.'%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSessionPurchaseConfirmation::class]]) : null;
            if (! $job instanceof SendSessionPurchaseConfirmation || $job->purchaseId !== $purchaseId) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSessionPurchaseConfirmation'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * The secret of the link of a path a confirmation carried, the first of them.
     *
     * @param  string  $text  The confirmation's values, as one text.
     * @param  string  $path  The page's path.
     */
    protected function secretIn(string $text, string $path): string
    {
        $this->assertSame(1, preg_match('#'.preg_quote(self::FRONTEND.$path, '#').'\?secret=([A-Za-z0-9_%-]+)#', $text, $found), 'The confirmation carries the link.');

        return rawurldecode($found[1] ?? '');
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    protected function exchanged(string $secret): array
    {
        $response = $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }
}
