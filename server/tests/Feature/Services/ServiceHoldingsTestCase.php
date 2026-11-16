<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\ServiceHoldings\AssignServiceRequest;
use App\Http\Requests\ServiceHoldings\ListServiceHoldingsRequest;
use App\Http\Requests\ServiceHoldings\TakeServiceRequest;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceTerm;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Services\ServiceHoldingPaidLines;
use App\Services\Services\ServiceHoldings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\ChargeFollowUps;
use Database\Fixtures\ServiceFixture;
use Database\Fixtures\ServiceHoldingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Payments\PaymentsTestCase;

/**
 * The base of the holdings part's integration and operation tests: the payments part's base, with its
 * real ledger, charger and worker, the fake payment plugin and the price quote that prices at face value,
 * and the real holdings answering which units are held; with the services and holdings fixtures.
 */
abstract class ServiceHoldingsTestCase extends PaymentsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, ListServiceHoldingsRequest::class, TakeServiceRequest::class, AssignServiceRequest::class];

    protected ServiceFixture $services;

    protected ServiceHoldingFixture $holdings;

    protected InstalledPlugin $plugin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The ledger's and the payments part's bases set every part's handler of a paid line and follow-up
        // of a charge aside; this one puts the holdings' back, the ones under test.
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::ServiceTerm, fn (): PaidLineHandler => $this->app->make(ServiceHoldingPaidLines::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::ServiceTaken, function (Charge $charge): void {
            $this->app->make(ServiceHoldings::class)->undoFailedTakes($charge);
        });
        $this->forgetHoldings();
        $this->services = $this->app->make(ServiceFixture::class);
        $this->holdings = $this->app->make(ServiceHoldingFixture::class);
        $this->plugin = $this->fakePlugin();
    }

    /**
     * Call an operation, as the base class does, forgetting the form request the call bound.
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
     * A member in good standing with a saved method whose charges end as a word chooses.
     *
     * @param  string  $word  How their charges end; null for no saved method.
     */
    protected function member(?string $word = 'succeeded'): Person
    {
        $person = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $person);
        if ($word !== null) {
            $this->savedFake($person, $this->plugin, $word);
        }

        return $person;
    }

    /**
     * A service's yearly term.
     *
     * @param  Service  $service  The service.
     */
    protected function yearly(Service $service): ServiceTerm
    {
        return $this->services->term($service, PlanTerm::Yearly);
    }

    /**
     * The holdings' writer.
     */
    protected function writer(): ServiceHoldings
    {
        return $this->app->make(ServiceHoldings::class);
    }

    /**
     * How many hooks of one name the outbox holds about one holding.
     *
     * @param  string  $hook  The hook's name.
     * @param  string  $holdingId  The holding's public id.
     */
    protected function hooksOfHolding(string $hook, string $holdingId): int
    {
        return DB::table('hook_outbox')->where('name', $hook)->whereRaw("ids->>'serviceHoldingId' = ?", [$holdingId])->count();
    }

    /**
     * Forget what holds the charger, the price quote or the ledger, so each is made again with what the
     * test bound.
     */
    protected function forgetHoldings(): void
    {
        foreach ([ServiceHoldings::class, ServiceHoldingFixture::class] as $holdsCharger) {
            $this->app->forgetInstance($holdsCharger);
        }
    }
}
