<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\PendingFailure;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step three, and one of the four declarations (docs/design.md SEC-7, API-10): the operation's rate
 * limit class, counted by Laravel's own limiter, the named limiter of the class's value. Over the limit,
 * or past the class's failure limit, the answer is `overLimit` with `Retry-After`, given before anything
 * the caller sent is looked at.
 *
 * The limiter counts every call it lets through as a failure of its source before the operation runs
 * ({@see PendingFailure}), so calls sent side by side are held at the failure number however many are
 * in flight. On the way out the step settles it ({@see FailureLimit}): kept when the answer is a refusal
 * of a type that fails, taken back for any other answer and for a call that ends in something thrown. Every refusal that leaves the layer after this step reaches
 * it as a {@see RefusalResponse}: one a later step answers, one a controller returns, which the answer
 * writer turns into one, and an exception, which Laravel's pipeline renders through the layer's
 * exception answers before it comes back here. A refusal over a limit, an unexpected failure and an
 * answer of an unavailable server are never counted, and nothing is counted for the class of the
 * webhook door, whose operation proves a call before any count is asked (SEC-26).
 *
 * Declared on a route as `RateLimit::using(RateLimitClass::Admin)`.
 */
final readonly class RateLimit
{
    /**
     * @param  ThrottleRequests  $throttle  Laravel's throttle.
     * @param  FailureLimit  $failures  Settles the failure counted for a call before it ran.
     */
    public function __construct(private ThrottleRequests $throttle, private FailureLimit $failures) {}

    /**
     * The declaration of a route's rate limit class.
     *
     * @param  RateLimitClass  $class  The class.
     */
    public static function using(RateLimitClass $class): string
    {
        return self::class.':'.$class->value;
    }

    /**
     * The rate limit class a route declares, read from its middleware as the operations' declarations are
     * read; null when it declares none.
     *
     * @param  Route  $route  The route.
     */
    public static function classOf(Route $route): ?RateLimitClass
    {
        foreach ($route->middleware() as $middleware) {
            if (str_starts_with($middleware, self::class.':')) {
                return RateLimitClass::tryFrom(substr($middleware, strlen(self::class) + 1));
            }
        }

        return null;
    }

    /**
     * Count the call against its class, and settle the failure counted for it before it ran.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $class  The class's value.
     *
     * @throws ThrottleRequestsException When the caller is over the limit.
     * @throws \Throwable What the rest of the layer throws, once the failure counted for the call is taken back.
     */
    public function handle(Request $request, Closure $next, string $class): Response
    {
        try {
            $response = $this->throttle->handle($request, $next, RateLimitClass::from($class)->value);
        } catch (\Throwable $thrown) {
            $pending = PendingFailure::takeFrom($request);
            if ($pending !== null) {
                $this->failures->settleFailure($pending, false);
            }

            throw $thrown;
        }
        $pending = PendingFailure::takeFrom($request);
        if ($pending !== null) {
            $this->failures->settleFailure($pending, $response instanceof RefusalResponse && $response->refusal->type()->isFailure());
        }

        return $response;
    }
}
