<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Http\Requests\Checkouts\CompleteCheckoutRequest;
use App\Http\Requests\Checkouts\RetryCheckoutRequest;
use App\Http\Requests\EventPurchases\StartEventPurchaseRequest;
use App\Http\Requests\Purchases\CompletePurchaseRequest;
use App\Http\Requests\Purchases\ReadPurchaseRequest;
use App\Http\Requests\Purchases\SignPurchaseAgreementRequest;
use App\Http\Requests\Purchases\StartPurchaseCheckoutRequest;
use App\Jobs\Registrations\SendEventPurchaseConfirmation;
use App\Models\Checkouts\Checkout;
use App\Models\Events\Event;
use App\Models\Payments\Charge;
use App\Models\Purchases\Purchase;
use App\Services\Checkouts\CheckoutOutcomes;
use App\Services\Events\EventRepository;
use App\Support\Events\EventInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Payments\ChargeFollowUps;
use App\Support\System\SystemSettings;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CheckoutGuard\GuardWindows;
use Tests\Support\FakeActorContext;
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
abstract class EventPurchasesTestCase extends RegistrationsTestCase
{
    /** The frontend's address the links of a confirmation open. */
    protected const string FRONTEND = 'https://members.example.org';

    /** The form requests the operations under test bind, forgotten after each call. */
    private const array FORM_REQUESTS = [StartEventPurchaseRequest::class, ReadPurchaseRequest::class, SignPurchaseAgreementRequest::class, CompletePurchaseRequest::class, StartPurchaseCheckoutRequest::class, CompleteCheckoutRequest::class, RetryCheckoutRequest::class];

    #[\Override]
    protected function setUp(): void
    {
        $this->travelTo(GuardWindows::next());
        parent::setUp();
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Checkout, function (Charge $charge): void {
            $this->app->make(CheckoutOutcomes::class)->charged($charge);
        });
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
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
     * An event made through the part, for everyone unless an audience is given, published, starting ten days from now.
     *
     * @param  int  $seats  Its seats.
     * @param  int  $nonmember  The nonmember's price, in minor units.
     * @param  int  $member  The member's price.
     * @param  ?int  $materials  The materials fee; null for none.
     * @param  bool  $agreementsAsked  Whether it asks the agreements of its place.
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  Its age lines.
     * @param  EventAudience  $audience  Who can come.
     */
    protected function openClass(int $seats = 3, int $nonmember = 4000, int $member = 2500, ?int $materials = null, bool $agreementsAsked = false, array $lines = [], EventAudience $audience = EventAudience::Everyone): Event
    {
        $start = $this->at(10);
        $input = new EventInput(
            pricingLevels: [new PricingLevelInput(null, null, null, $this->money($member), $this->money($nonmember), $materials === null ? null : $this->money($materials), null)],
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'pricingLevels', 'agreementsAsked'],
            title: 'Sample class for anyone',
            categoryIds: [$this->category->id],
            audience: $audience,
            seats: $seats,
            agreementsAsked: $agreementsAsked,
            ageLines: $lines,
        );
        $book = $this->app->make(EventRepository::class);
        $event = $book->create($input, null, EventFixture::inAreas(), [EventFixture::meetingIn($this->ground->area(), null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * A published event for everyone with several pricing levels (EVT-43), ten days from now, made through
     * the events part.
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: ?int, 4?: ?int}>  $levels  Each level's name, member's price, nonmember's price and materials fee, in minor units, and its number where it has one.
     * @param  int  $seats  Its seats, where no level has a number: one with a number limits its seats by its levels alone.
     */
    protected function leveledEvent(array $levels, int $seats = 10): Event
    {
        $start = $this->at(10);
        $input = new EventInput(
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'pricingLevels', 'agreementsAsked'],
            title: 'Sample kit class',
            categoryIds: [$this->category->id],
            audience: EventAudience::Everyone,
            seats: array_filter($levels, static fn (array $level): bool => ($level[4] ?? null) !== null) === [] ? $seats : null,
            pricingLevels: array_map(fn (array $level): PricingLevelInput => new PricingLevelInput(null, $level[0], null, $this->money($level[1]), $this->money($level[2]), $level[3] === null ? null : $this->money($level[3]), $level[4] ?? null), $levels),
            agreementsAsked: false,
            ageLines: [],
        );
        $book = $this->app->make(EventRepository::class);
        $event = $book->create($input, null, EventFixture::inAreas(), [EventFixture::meetingIn($this->ground->area(), null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * The public ids of an event's own pricing levels, by name.
     *
     * @param  Event  $event  The event.
     * @return array<string, string>
     */
    protected function levelIds(Event $event): array
    {
        return DB::table('pricing_levels')->where('event_id', $event->id)->pluck('public_id', 'name')->all();
    }

    /**
     * Buy seats at an event through the operation.
     *
     * @param  Event  $event  The event.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Who calls; nobody signed in where none.
     * @return TestResponse<Response>
     */
    protected function buy(Event $event, array $body, array $headers = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/purchases', $body, [...$headers, 'Idempotency-Key' => 'buy-'.$this->unknownId()->value]);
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
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendEventPurchaseConfirmation::class]]) : null;
            if (! $job instanceof SendEventPurchaseConfirmation || $job->purchaseId !== $purchaseId) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendEventPurchaseConfirmation'), function () use ($job): bool {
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
