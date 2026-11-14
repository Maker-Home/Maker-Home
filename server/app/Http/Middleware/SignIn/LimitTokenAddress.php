<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignIn;

use App\Services\SignIn\TokenAddressLimiter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rate limit of the token address, of the sign-in class (docs/design.md SEC-7, SEC-55, API-14,
 * R109): a call is counted against the address of the browser it is made for, as a frontend's key
 * states it, or else against the connection's, and a key or a client the address refused is counted
 * against it as a refused credential ({@see TokenAddressLimiter}). A call answered with tokens is taken
 * back from the address's count. Over a limit the answer is `overLimit` with `Retry-After`, which the
 * token address writes in OAuth's terms.
 */
final readonly class LimitTokenAddress
{
    /**
     * @param  TokenAddressLimiter  $limits  Counts the call.
     */
    public function __construct(private TokenAddressLimiter $limits) {}

    /**
     * Count the call, and refuse it over the limit.
     *
     * @param  Request  $request  The call to the token address.
     * @param  Closure(Request): Response  $next  Who acts there, and Passport's token address.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $refused = $this->limits->limitCall($request);
        if ($refused !== null) {
            return $refused;
        }

        return $this->limits->countRefusedClient($request, $this->limits->takeBackIssued($request, $next($request)));
    }
}
