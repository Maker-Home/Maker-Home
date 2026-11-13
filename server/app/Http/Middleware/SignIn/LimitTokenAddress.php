<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignIn;

use App\Services\SignIn\TokenAddressLimiter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rate limit of the token address, of the sign-in class (docs/design.md SEC-7, SEC-55, API-14):
 * a call is counted against the registered client it names at the address it comes from, and a call
 * that names none against its address ({@see TokenAddressLimiter}). Over the limit the answer is
 * `overLimit` with `Retry-After`, which the token address writes in OAuth's terms.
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
        return $this->limits->limitCall($request) ?? $next($request);
    }
}
