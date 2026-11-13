<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Catalogue\RateLimitClass;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step three, and one of the four declarations (docs/design.md SEC-7, API-10): the operation's rate
 * limit class, counted by Laravel's own limiter, the named limiter of the class's value. Over the limit,
 * Laravel's throttle throws, and the answer is `overLimit` with `Retry-After`.
 *
 * Declared on a route as `RateLimit::using(RateLimitClass::Admin)`.
 */
final readonly class RateLimit
{
    /**
     * @param  ThrottleRequests  $throttle  Laravel's throttle.
     */
    public function __construct(private ThrottleRequests $throttle) {}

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
     * Count the call against its class.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $class  The class's value.
     *
     * @throws ThrottleRequestsException When the caller is over the limit.
     */
    public function handle(Request $request, Closure $next, string $class): Response
    {
        return $this->throttle->handle($request, $next, RateLimitClass::from($class)->value);
    }
}
