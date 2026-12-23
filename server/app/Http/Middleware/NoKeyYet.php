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
 * The refusal of a key calling alone, for an operation whose own code names a person and never a key as the
 * one who did it (PRM-14, API-22).
 *
 * Such a key may hold the operation's permission and is still answered `noCredential`, after the
 * permission step and before the path's records, the input or anything else is read, so nothing is
 * written. A person's token, alone or beside a key, passes. Every operation that declares it is a row
 * of the census the route walk holds, and the row and the declaration go together.
 */
final readonly class NoKeyYet
{
    /**
     * Answer a key alone, and let every other caller through.
     *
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
