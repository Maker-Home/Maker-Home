<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declared beside {@see KeepIdempotency} by an operation that is refused without an `Idempotency-Key`
 * (docs/design.md API-4, PAY-16): one whose repeat would move money twice and that has nothing else to
 * tell a repeat from a second act, such as a payment an admin records by hand. A call without the header
 * is refused `idempotencyKeyNeeded` just before the key is looked at, so nothing is done; with it, the
 * call goes on to the key's own step. Only an operation that keeps idempotency may declare it, and the
 * route walk fails one that does not.
 *
 * Declared on a route as `RequireIdempotencyKey::class`, beside `KeepIdempotency::class`.
 */
final readonly class RequireIdempotencyKey
{
    /**
     * Refuse a call that carries no key.
     *
     * @param  Request  $request  The request.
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
