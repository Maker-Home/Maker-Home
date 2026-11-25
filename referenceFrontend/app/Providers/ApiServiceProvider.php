<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ApiTransport;
use App\Enums\EnvironmentName;
use App\Services\Admin\KeptFields;
use App\Services\Api\ApiCallLog;
use App\Services\Api\CallerAddress;
use App\Services\Api\HttpApiTransport;
use App\Services\Api\KeptApiCalls;
use App\Services\Api\RecordingApiTransport;
use App\Services\Api\RequestDeadline;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * The API as the frontend reaches it: the generated client over {@see HttpApiTransport}, and the
 * frontend's own caller-address function with the front's header from the wiring. The transport is
 * made for the request it serves, so it states that request's address and id, and keeps to that
 * request's deadline and gives a write the whole wait config/frontend.php sets for it. On a development
 * site alone the client reaches the transport through {@see RecordingApiTransport}, which writes each
 * call to the request's {@see ApiCallLog} for the development bar (D236, R571); elsewhere nothing records.
 * What the bar opens of a call is kept for the browser's session by {@see KeptApiCalls}, within the bounds
 * config/frontend.php sets (D275, R665).
 *
 * The pool of reads sent together ({@see ApiPool}) is one for each request, bound scoped, so every reader
 * of a page adds its reads to the same round. It reaches the API through the client's own transport, the
 * recorder included, and sends at most the number of calls at once that config/frontend.php sets.
 */
final class ApiServiceProvider extends ServiceProvider
{
    /**
     * Bind the client, the pool, the transport, the caller-address function, the request's deadline, and the
     * development bar's log and kept calls.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ApiCallLog::class, static fn (): ApiCallLog => new ApiCallLog(self::number('frontend.dev_bar_body_most_bytes')));
        $this->app->bind(KeptApiCalls::class, static fn (Application $app): KeptApiCalls => new KeptApiCalls(
            new KeptFields($app->make(Encrypter::class), $app->make(ClockInterface::class), self::text('session.kept_api_calls')),
            $app->make(ClockInterface::class),
            self::number('frontend.dev_bar_calls_kept'),
            self::number('frontend.dev_bar_minutes_kept'),
        ));
        $this->app->bind(ApiClient::class, static fn (Application $app): ApiClient => new ApiClient(self::recorded($app, $app->make(ApiTransport::class))));
        $this->app->scoped(ApiPool::class, static fn (Application $app): ApiPool => new ApiPool(self::recorded($app, $app->make(ApiTransport::class))));
        $this->app->bind(ApiTransport::class, static fn (Application $app): HttpApiTransport => $app->make(HttpApiTransport::class, [
            'writeWait' => self::seconds('frontend.write_wait_seconds'),
            'poolConcurrency' => self::number('frontend.api_pool_concurrency'),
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
     * The transport the client and the pool reach the API through: on a development site, through the
     * recorder of the development bar.
     *
     * @param  Application  $app  The application.
     * @param  ApiTransport  $transport  The transport that makes the calls.
     */
    private static function recorded(Application $app, ApiTransport $transport): ApiTransport
    {
        return $app->make(EnvironmentName::class)->servesDevelopmentPages()
            ? new RecordingApiTransport($transport, $app->make(ApiCallLog::class))
            : $transport;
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

    /**
     * A whole number the frontend's configuration sets.
     *
     * @param  string  $key  Its configuration key.
     *
     * @throws \LogicException When the configuration does not hold a whole number there.
     */
    private static function number(string $key): int
    {
        $number = config($key);

        return is_int($number) ? $number : throw new \LogicException("The configuration holds no whole number at {$key}.");
    }

    /**
     * A text the frontend's configuration sets.
     *
     * @param  string  $key  Its configuration key.
     *
     * @throws \LogicException When the configuration does not hold a text there.
     */
    private static function text(string $key): string
    {
        $text = config($key);

        return is_string($text) ? $text : throw new \LogicException("The configuration holds no text at {$key}.");
    }
}
