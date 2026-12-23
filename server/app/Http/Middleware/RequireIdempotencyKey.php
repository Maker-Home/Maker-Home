<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The refusal of a call that carries no `Idempotency-Key` where the operation requires one (API-4, PAY-16).
 *
 * An operation declares it beside the idempotency step where a repeat would move money twice and nothing
 * else tells a repeat from a second act, such as a payment an admin records by hand. A call without the
 * header is refused `idempotencyKeyNeeded` before the key is looked at, so nothing is done. Only an
 * operation that keeps idempotency may declare it, and the route walk fails one that does not.
 */
final readonly class RequireIdempotencyKey
{
    /**
     * Refuse a call that carries no key.
     *
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has(KeepIdempotency::HEADER)) {
            return new RefusalResponse(StandardRefusals::idempotencyKeyNeeded());
        }

        return $next($request);
    }
}
