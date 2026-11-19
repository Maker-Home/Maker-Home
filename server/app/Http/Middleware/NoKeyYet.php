<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An operation that does not yet record a key as the one who did it (docs/design.md PRM-14, API-22): its own
 * code names a person as the actor, so a key that calls alone, which may hold its permission, is answered
 * `noCredential` ({@see StandardRefusals::noKeyYet()}) after the permission step and before its path's
 * records, its input or anything else is read, and nothing is written. A person's token, alone or beside a
 * key, passes. Every operation that declares it is a row of the census the route walk holds, and the row
 * and this declaration go together when the operation records the key.
 *
 * Declared on a route as `NoKeyYet::class`.
 */
final readonly class NoKeyYet
{
    /**
     * Answer a key alone, and let every other caller through.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Caller::of($request)->credential === CredentialType::IntegrationKey) {
            return new RefusalResponse(StandardRefusals::noKeyYet());
        }

        return $next($request);
    }
}
