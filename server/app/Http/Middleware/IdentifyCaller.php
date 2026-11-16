<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CallerAddress;
use App\Contracts\CallerIdentifier;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step one of an operation (docs/design.md SSO-14): who the caller is, asked of the one caller
 * identifier. A credential that is not good is refused here, and counted against the caller's address
 * first, so that one address guessing credentials is answered `overLimit` once it is over its limit; no
 * credential at all is nobody, whom the permission step refuses when the operation is not public.
 *
 * The address a refusal is counted against is the caller-address function's (SEC-54, API-17): where a
 * good key came beside the refused token, the address that key may state, so a frontend calling for
 * a person whose token has ended is not limited at its own address for that person; otherwise the
 * connection's.
 */
final readonly class IdentifyCaller
{
    /**
     * @param  CallerIdentifier  $identifier  Reads the credentials.
     * @param  Context  $context  Laravel's Context, which names the actor on every log line.
     * @param  RefusedCredentialLimit  $refusedCredentials  Counts each refused credential against the address.
     * @param  CallerAddress  $addresses  The address a good key beside a refused token states.
     */
    public function __construct(
        private CallerIdentifier $identifier,
        private Context $context,
        private RefusedCredentialLimit $refusedCredentials,
        private CallerAddress $addresses,
    ) {}

    /**
     * Identify the caller.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $caller = $this->identifier->identify($request);
        if ($caller instanceof Refusal) {
            return $this->refusedCredentials->refusedCredential($this->refusedAt($request)) ?? new RefusalResponse($caller);
        }
        $caller->keepOn($request);
        $this->context->add(LogContextKey::Actor->value, $caller->logName());

        return $next($request);
    }

    /**
     * The address a refused credential is counted against.
     *
     * @param  Request  $request  The request, whose connection the layer has read.
     */
    private function refusedAt(Request $request): string
    {
        $connection = AddressFacts::of($request);
        $key = VerifiedIntegrationKey::besideRefusedToken($request);
        if ($key === null) {
            return $connection->callerAddress();
        }
        $facts = $this->addresses->ofCaller($request, $connection, new Caller(CredentialType::IntegrationKey, integrationKeyId: $key->id));

        return $facts instanceof AddressFacts ? $facts->callerAddress() : $connection->callerAddress();
    }
}
