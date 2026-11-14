<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Contracts\Services\UnitOccupancy;
use App\Http\Requests\Services\AddServiceUnitRequest;
use App\Http\Requests\Services\ChangeServiceRequest;
use App\Http\Requests\Services\ChangeServiceUnitRequest;
use App\Http\Requests\Services\CreateServiceRequest;
use Database\Fixtures\ServiceFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Pricing\PricingTestCase;
use Tests\Support\Services\FakeUnitOccupancy;

/**
 * The base of the services part's integration and operation tests: the pricing part's base, whose
 * callers, roles, tax classes and settings it uses, with units held only where a test says so, in place
 * of the holdings part, and the services fixture.
 */
abstract class ServicesTestCase extends PricingTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateServiceRequest::class, ChangeServiceRequest::class, AddServiceUnitRequest::class, ChangeServiceUnitRequest::class];

    protected FakeUnitOccupancy $occupancy;

    protected ServiceFixture $services;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->occupancy = new FakeUnitOccupancy;
        $this->app->instance(UnitOccupancy::class, $this->occupancy);
        $this->services = $this->app->make(ServiceFixture::class);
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
}
