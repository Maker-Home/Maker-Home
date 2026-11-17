<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Items\UnitOccupancy;
use App\Http\Requests\Items\AddItemUnitRequest;
use App\Http\Requests\Items\ChangeItemRequest;
use App\Http\Requests\Items\ChangeItemUnitRequest;
use App\Http\Requests\Items\CreateItemRequest;
use Database\Fixtures\ItemFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Pricing\PricingTestCase;
use Tests\Support\Items\FakeUnitOccupancy;

/**
 * The base of the items part's integration and operation tests: the pricing part's base, whose
 * callers, roles, tax classes and settings it uses, with units held only where a test says so, in place
 * of the holdings part, and the items fixture.
 */
abstract class ItemsTestCase extends PricingTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateItemRequest::class, ChangeItemRequest::class, AddItemUnitRequest::class, ChangeItemUnitRequest::class];

    protected FakeUnitOccupancy $occupancy;

    protected ItemFixture $items;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->occupancy = new FakeUnitOccupancy;
        $this->app->instance(UnitOccupancy::class, $this->occupancy);
        $this->items = $this->app->make(ItemFixture::class);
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
