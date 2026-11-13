<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\ApiTransport;
use App\Services\Api\CallerAddress;
use App\Services\Api\HttpApiTransport;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The API as the frontend reaches it: the generated client over {@see HttpApiTransport}, and the
 * frontend's own caller-address function with the front's header from the wiring. The transport is
 * made for the request it serves, so it states that request's address and id.
 */
final class ApiServiceProvider extends ServiceProvider
{
    /**
     * Bind the transport and the caller-address function.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(ApiTransport::class, HttpApiTransport::class);
        $this->app->singleton(CallerAddress::class, static fn (Application $app): CallerAddress => new CallerAddress(
            $app->make(FrontendWiring::class)->frontAddressHeader,
        ));
    }
}
