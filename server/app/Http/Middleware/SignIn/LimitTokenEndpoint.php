<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignIn;

use App\Services\SignIn\TokenEndpointLimiter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rate limit of the token address, of the sign-in class (docs/design.md SEC-7, SEC-55, API-14,
 * R109, R203): the library judges the call first; a call it answers without tokens is then counted
 * against the address of the browser it is made for, as a frontend's key states it, or else against the
 * connection's, a key or a client the address refused is counted against it as a refused credential, and
 * any other answer from 400 to 499 but 429 as a failure of the class ({@see TokenEndpointLimiter}). A call
 * answered with tokens is counted against no address. Over a limit, or past the class's number of
 * failures, the answer is `overLimit` with `Retry-After`, which the token address writes in OAuth's terms.
 */
final readonly class LimitTokenEndpoint
{
    /**
     * @param  TokenEndpointLimiter  $limits  Counts the call.
     */
    public function __construct(private TokenEndpointLimiter $limits) {}

    /**
     * Let the library judge the call, then count an answer without tokens, and refuse it over the limit.
     *
     * @param  Request  $request  The call to the token address.
     * @param  Closure(Request): Response  $next  Who acts there, and Passport's token address.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $refused = $this->limits->prepareCall($request);
        if ($refused !== null) {
            return $refused;
        }

        return $this->limits->judgeResponse($request, $next($request));
    }
}
