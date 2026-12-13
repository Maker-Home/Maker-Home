<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\HookAnnouncer;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\Agreements\SignAgreementRequest;
use App\Http\Requests\Memberships\StartMembershipPurchaseRequest;
use App\Http\Requests\Purchases\SignPurchaseAgreementRequest;
use App\Http\Requests\Purchases\StartPurchaseCheckoutRequest;
use App\Models\Documents\Document;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Billing\MembershipTermPaid;
use App\Services\Documents\DocumentRepository;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Checkouts\CheckoutsTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * The base of the joining part's tests, on the checkouts part's: real checkouts, charges, the ledger and
 * the charge's worker over the fake payment plugin, with the real prices and the real handler of a
 * membership's paid term, so a join paid ends as a member in good standing. Each test's agreement is the
 * only one that holds memberships, from the day after it was made, which is the test's today.
 */
abstract class JoiningTestCase extends CheckoutsTestCase
{
    /** The form requests a join calls, forgotten after each call. */
    private const array FORM_REQUESTS = [StartMembershipPurchaseRequest::class, SignPurchaseAgreementRequest::class, StartPurchaseCheckoutRequest::class, SignAgreementRequest::class];

    protected InstalledPlugin $plugin;

    protected Document $agreement;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PriceQuotes::class);
        // Every part announces to the one recorder the memberships' base binds, so a test reads the hooks
        // of a join in the order they were announced.
        $this->swap(HookAnnouncer::class, $this->hooks);
        $this->app->forgetInstance(Ledger::class);
        // The agreements part keeps its book and its signatures as one each, which hold the settings and the
        // announcer bound when they were first made.
        foreach ([DocumentRepository::class, AgreementSignatures::class, AgreementRepository::class] as $kept) {
            $this->app->forgetInstance($kept);
        }
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, fn (): PaidLineHandler => $this->app->make(MembershipTermPaid::class));
        $this->plugin = $this->fakePlugin();
        $this->settings->set(AgreementsSettings::HOLD_MEMBERSHIPS_FROM, $this->fixture->day(0));
        $book = $this->app->make(TestAgreements::class);
        $made = $book->create('A sample agreement', 'The agreement\'s first text.', [AgreementRequiredFor::Membership], null);
        $this->assertInstanceOf(Document::class, $made);
        $this->agreement = $made;
        foreach ($this->stored(Document::class)->whereNotNull('signing_holds_memberships_from')->whereNull('retired_at')->whereKeyNot($made->id)->get() as $other) {
            $book->change($other, [], $other->signing_lifetime_days);
        }
        // An agreement holds memberships from the day after it is made.
        $this->travel(1)->days();
    }

    /**
     * Call an operation, forgetting the form requests a join calls after it.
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
     * What a visitor types, with an address of the test's own.
     *
     * @param  array<string, mixed>  $more  Fields to add or replace.
     * @return array<string, mixed>
     */
    protected function visitor(array $more = []): array
    {
        return [
            'legalName' => 'Sample Joiner',
            'email' => 'joiner-'.bin2hex(random_bytes(6)).'@example.org',
            'dateOfBirth' => $this->people->bornYearsAgo(30)->format('Y-m-d'),
            ...$more,
        ];
    }

    /**
     * Start to join a plan through the operation.
     *
     * @param  Plan  $plan  The plan.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    protected function join(Plan $plan, array $body, array $headers = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/plans/'.$plan->public_id.'/purchases', $body, $headers);
    }

    /**
     * Start to join and expect a purchase: its id and its secret.
     *
     * @param  Plan  $plan  The plan.
     * @param  array<string, mixed>  $body  What is sent.
     * @param  array<string, string>  $headers  Who calls.
     * @return array{0: string, 1: string}
     */
    protected function joined(Plan $plan, array $body, array $headers = []): array
    {
        $started = $this->join($plan, $body, $headers)->assertStatus(201);

        return [(string) $started->json('purchase.id'), (string) $started->json('secret')];
    }

    /**
     * Sign, for the visitor, each agreement the purchase asks, through the operation.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     */
    protected function signAll(string $purchaseId, string $secret): void
    {
        $read = $this->callOperation('GET', '/api/v1/purchases/'.$purchaseId.'?secret='.urlencode($secret))->assertStatus(200);
        foreach ((array) $read->json('agreements') as $asked) {
            $this->assertIsArray($asked);
            $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/agreementSignatures', [
                'secret' => $secret,
                'documentId' => $asked['documentId'],
                'versionNumber' => $asked['versionNumber'],
                'nameAsSigned' => 'Sample Joiner',
            ])->assertStatus(200);
        }
    }

    /**
     * Start a checkout of the purchase at the test's plugin.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @return TestResponse<Response>
     */
    protected function checkout(string $purchaseId, string $secret): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $purchaseId)]);
    }

    /**
     * Pay the purchase, as the payer's browser does, and work the charge.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @param  string  $outcome  The outcome the fake's entry chooses.
     * @return array{0: string, 1: string} The checkout's id and secret.
     */
    protected function payFor(string $purchaseId, string $secret, string $outcome = 'succeeded'): array
    {
        $begun = $this->checkout($purchaseId, $secret)->assertStatus(201);
        $id = (string) $begun->json('checkout.id');
        $checkoutSecret = (string) $begun->json('secret');
        $this->complete($id, $checkoutSecret, $outcome)->assertStatus(202);
        $this->work();

        return [$id, $checkoutSecret];
    }

    /**
     * The purchase as stored now.
     *
     * @param  string  $purchaseId  Its public id.
     */
    protected function purchase(string $purchaseId): Purchase
    {
        $purchase = $this->stored(Purchase::class)->where('public_id', $purchaseId)->sole();
        $this->assertInstanceOf(Purchase::class, $purchase);

        return $purchase;
    }

    /**
     * The people whose address messages go to is one, ignoring case.
     *
     * @param  string  $email  The address.
     * @return list<Person>
     */
    protected function peopleAt(string $email): array
    {
        $ids = $this->stored(ContactPoint::class)->whereRaw('lower(value) = lower(?)', [$email])->pluck('person_id')->all();

        return array_values($this->stored(Person::class)->whereIn('id', $ids)->get()->all());
    }
}
