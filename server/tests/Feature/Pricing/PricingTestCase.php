<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Http\Requests\Pricing\AddTaxRateRequest;
use App\Http\Requests\Pricing\ChangeDiscountCodeRequest;
use App\Http\Requests\Pricing\ChangeTaxClassRequest;
use App\Http\Requests\Pricing\CreateDiscountCodeRequest;
use App\Http\Requests\Pricing\ListDiscountCodeClaimsRequest;
use App\Http\Requests\Pricing\QuotePriceRequest;
use App\Http\Requests\Pricing\SetLineKindTaxClassRequest;
use App\Http\Requests\Pricing\SetServiceTaxClassRequest;
use App\Services\Pricing\DiscountCodes;
use App\Support\System\SystemSettings;
use Database\Fixtures\PricingFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The base of the pricing part's integration and operation tests: the memberships part's base, whose
 * callers, roles, plans and settings it uses, with the organization charging in dollars and the pricing
 * fixture. What the part holds that read the settings is made afresh for each test.
 */
abstract class PricingTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [ChangeTaxClassRequest::class, SetLineKindTaxClassRequest::class, SetServiceTaxClassRequest::class, AddTaxRateRequest::class, CreateDiscountCodeRequest::class, ChangeDiscountCodeRequest::class, ListDiscountCodeClaimsRequest::class, QuotePriceRequest::class];

    protected PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        foreach ([PriceQuotes::class, DiscountCodes::class, RefusedCredentialLimit::class, PricingFixture::class] as $readsSettings) {
            $this->app->forgetInstance($readsSettings);
        }
        $this->pricing = $this->app->make(PricingFixture::class);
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
