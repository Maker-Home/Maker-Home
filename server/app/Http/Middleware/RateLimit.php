<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Support\Api\FailedResponse;
use App\Support\Api\OperationDeclarations;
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
 * of a type that fails, or, on an operation that declares it counts marked answers, an answer its code
 * marked as a failure ({@see FailedResponse}); taken back for any other answer and for a call that ends in
 * something thrown. A mark on an operation that does not declare it is a fault of the code, never passed
 * over in silence: the step throws, and the call is answered `unexpected`. On a route that is not an
 * operation (the sign-in pages' layer, the specification page, the security contact file) no mark is
 * read, and refusals are counted by their type alone. Every refusal that leaves the layer after this step
 * reaches it as a {@see RefusalResponse}: one a later step answers, one a controller returns, which the
 * answer writer turns into one, and an exception, which Laravel's pipeline renders through the layer's
 * exception answers before it comes back here. A refusal over a limit, an unexpected failure and an
 * answer of an unavailable server are never counted, and nothing is counted for the class of the
 * webhook door, whose operation proves a call before any count is asked (SEC-26).
 *
 * Declared on a route as `RateLimit::using(RateLimitClass::Admin)`, or, by an operation whose ordinary
 * answers may be failures, as `RateLimit::countingMarkedResponses(RateLimitClass::AccessCheck)`.
 */
final readonly class RateLimit
{
    /** The declaration's second word: the step also counts an answer marked as a failure. */
    public const string COUNTS_MARKED_RESPONSES = 'countsMarkedResponses';

    /**
     * @param  ThrottleRequests  $throttle  Laravel's throttle.
     * @param  FailureLimit  $failures  Settles the failure counted for a call before it ran.
     * @param  OperationDeclarations  $operations  Says whether a route is an operation.
     */
    public function __construct(private ThrottleRequests $throttle, private FailureLimit $failures, private OperationDeclarations $operations) {}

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
     * The declaration of an operation's rate limit class, by which the step also counts an answer the
     * operation's code marks as a failure ({@see FailedResponse}).
     *
     * @param  RateLimitClass  $class  The class.
     */
    public static function countingMarkedResponses(RateLimitClass $class): string
    {
        return self::using($class).','.self::COUNTS_MARKED_RESPONSES;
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
                return RateLimitClass::tryFrom(explode(',', substr($middleware, strlen(self::class) + 1), 2)[0]);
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
     * @param  string  $marked  {@see COUNTS_MARKED_RESPONSES} where the route declares it; empty otherwise.
     *
     * @throws ThrottleRequestsException When the caller is over the limit.
     * @throws \LogicException When the declaration's second word is not one, or an operation that does not
     *                         declare it counts marked answers marks one.
     * @throws \Throwable What the rest of the layer throws, once the failure counted for the call is taken back.
     */
    public function handle(Request $request, Closure $next, string $class, string $marked = ''): Response
    {
        $countsMarked = match ($marked) {
            '' => false,
            self::COUNTS_MARKED_RESPONSES => true,
            default => throw new \LogicException("A rate limit class is declared with the word '{$marked}', where it takes only ".self::COUNTS_MARKED_RESPONSES.'.'),
        };
        FailedResponse::watch($request);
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
        $failed = ($response instanceof RefusalResponse && $response->refusal->type()->isFailure()) || $this->markCounts($request, $countsMarked, $pending);
        if ($pending !== null) {
            $this->failures->settleFailure($pending, $failed);
        }

        return $response;
    }

    /**
     * Whether a mark on the call's answer makes it a failure: on an operation that declares it counts
     * marked answers, yes; on a route that is not an operation, the mark is not read.
     *
     * @param  Request  $request  The call.
     * @param  bool  $countsMarked  Whether the route declares that it counts marked answers.
     * @param  ?PendingFailure  $pending  The failure counted for the call before it ran, taken back before a throw.
     *
     * @throws \LogicException When an operation that does not declare it marks its answer.
     */
    private function markCounts(Request $request, bool $countsMarked, ?PendingFailure $pending): bool
    {
        if (! FailedResponse::isMarked($request)) {
            return false;
        }
        $route = $request->route();
        if (! $route instanceof Route || ! $this->operations->isOperation($route)) {
            return false;
        }
        if ($countsMarked) {
            return true;
        }
        if ($pending !== null) {
            $this->failures->settleFailure($pending, false);
        }

        throw new \LogicException('The operation at '.$route->uri().' marked its answer as a failure, and does not declare that its rate limit counts marked answers: it would be passed over in silence (SEC-7).');
    }
}
