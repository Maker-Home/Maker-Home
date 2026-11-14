<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignIn;

use App\Enums\Catalogue\TokenScope;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the authorization address asks of every client before Passport sees the request (docs/design.md
 * API-14, API-24, R56): a PKCE challenge made with SHA-256, and the one scope a client asks for there.
 *
 * Passport demands PKCE only of a public client and accepts the `plain` method, and every client here is
 * confidential, so the check is here: a request with no `code_challenge`, or with a method other than
 * `S256`, is refused. A client asks only for the scope of everything the person may do; every other
 * scope is given by the operation that issues its token. A request that carries `prompt` is refused:
 * the library would act on `prompt=login` by signing the browser out of the sign-in pages, and a GET
 * that any site can link to must change nothing. A refusal is OAuth's, `error` and
 * `error_description`, answered to the browser and never sent to the return address, which is not yet
 * known to be the client's.
 */
final readonly class RequireS256Challenge
{
    /** The one challenge method accepted. */
    private const string METHOD = 'S256';

    /**
     * Refuse a request without an S256 challenge, with another scope, or with a prompt.
     *
     * @param  Request  $request  The request to the authorization address.
     * @param  Closure(Request): Response  $next  Passport's authorization.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $challenge = $request->query('code_challenge');
        if (! is_string($challenge) || $challenge === '') {
            return self::refusal('invalid_request', 'Every client uses PKCE: send code_challenge, made with S256.');
        }
        if ($request->query('code_challenge_method') !== self::METHOD) {
            return self::refusal('invalid_request', 'The code challenge method is S256, and no other.');
        }
        $scope = $request->query('scope');
        if (! is_string($scope) || TokenScope::tryFrom($scope)?->grantedAtAuthorizationAddress() !== true) {
            return self::refusal('invalid_scope', 'A client asks for the scope everything here, and no other.');
        }
        if ($request->query->has('prompt')) {
            return self::refusal('invalid_request', 'The authorization address takes no prompt: a browser signed in is not asked again.');
        }

        return $next($request);
    }

    /**
     * An OAuth refusal.
     *
     * @param  string  $error  OAuth's error code.
     * @param  string  $description  What is wrong, for the client's developer.
     */
    private static function refusal(string $error, string $description): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'error_description' => $description], 400);
    }
}
