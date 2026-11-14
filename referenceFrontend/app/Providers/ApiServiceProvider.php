<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\ApiTransport;
use App\Services\Api\CallerAddress;
use App\Services\Api\HttpApiTransport;
use App\Services\Api\RequestDeadline;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * The API as the frontend reaches it: the generated client over {@see HttpApiTransport}, and the
 * frontend's own caller-address function with the front's header from the wiring. The transport is
 * made for the request it serves, so it states that request's address and id, and keeps to that
 * request's deadline and gives a write the whole wait config/frontend.php sets for it.
 */
final class ApiServiceProvider extends ServiceProvider
{
    /**
     * Bind the transport, the caller-address function and the request's deadline.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(ApiTransport::class, static fn (Application $app): HttpApiTransport => $app->make(HttpApiTransport::class, [
            'writeWait' => self::seconds('frontend.write_wait_seconds'),
        ]));
        $this->app->singleton(CallerAddress::class, static fn (Application $app): CallerAddress => new CallerAddress(
            $app->make(FrontendWiring::class)->frontAddressHeader,
        ));
        $this->app->bind(RequestDeadline::class, static fn (Application $app): RequestDeadline => new RequestDeadline(
            $app->make(ClockInterface::class),
            $app->make(Repository::class),
            self::seconds('frontend.request_deadline_seconds'),
        ));
    }

    /**
     * A number of seconds the frontend's configuration sets.
     *
     * @param  string  $key  Its configuration key.
     *
     * @throws \LogicException When the configuration does not hold a whole number there.
     */
    public static function seconds(string $key): int
    {
        $seconds = config($key);

        return is_int($seconds) ? $seconds : throw new \LogicException("The configuration holds no number of seconds at {$key}.");
    }
}
