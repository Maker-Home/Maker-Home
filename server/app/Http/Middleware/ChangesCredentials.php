<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Catalogue\CredentialChange;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one closure of delegated credentials (docs/design.md PRM-14, API-10, API-18), declared by an
 * operation where it applies, and run at the scope step: an operation that changes how the caller's own
 * person signs in, or makes a personal token, a key or another person's temporary password, refuses a
 * personal token and a key alone
 * `scopeExcludes`. So a leaked token or key is cured by revoking it: nothing it can do outlasts that, and it
 * can take nothing of its person's sign-in. Every other operation is open to them, within what their person
 * or their permissions allow. A browser's token, alone or beside a frontend's key, passes.
 *
 * Declared on a route as `ChangesCredentials::using(CredentialChange::Password)`.
 */
final readonly class ChangesCredentials
{
    /**
     * The declaration of what an operation changes of a sign-in or a credential.
     *
     * @param  CredentialChange  $change  What it changes.
     */
    public static function using(CredentialChange $change): string
    {
        return self::class.':'.$change->value;
    }

    /**
     * Refuse a personal token and a key alone.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $change  The declared value, which the route walk holds to the catalogue.
     */
    public function handle(Request $request, Closure $next, string $change): Response
    {
        if (self::shuts(Caller::of($request))) {
            return new RefusalResponse(StandardRefusals::scopeExcludes());
        }

        return $next($request);
    }

    /**
     * Whether the closure shuts a caller out: a personal token, whatever comes beside it, and a key alone.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public static function shuts(Caller $caller): bool
    {
        return $caller->credential === CredentialType::PersonalToken || $caller->credential === CredentialType::IntegrationKey;
    }
}
