<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\PlainHttp;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first rule for plain HTTP from legacy hardware (docs/design.md SEC-68, SEC-54), for every request,
 * once the request has its id and its log line and before anything of it is read: after the steps that
 * only shape every answer (the origin rule, the time limit, no-store), so its refusal is answered as every
 * answer is. This is not secure, it is known not to be, and
 * it is kept only until the legacy hardware is removed.
 *
 * A request held to the rule ({@see PlainHttp::holds()}) is passed on only where its method and its
 * address, as they were sent and whole, are exactly one of the three calls ({@see PlainHttp::CALLS}).
 * Anything else is refused at once, `httpsRequired`: another path or method, HEAD among them, a POST that
 * asks the framework for another method by a header or a form field, an encoded,
 * dotted or doubled form of a path, a trailing slash, any query string. No key is looked up, no page is
 * drawn and no route is matched. The web server is a first line and this the exact one.
 */
final readonly class LimitPlainHttp
{
    /**
     * Pass a request taken whole, or one of the three calls; refuse any other held to the rule.
     *
     * @param  Request  $request  The request, as it arrived.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! PlainHttp::holds($request)) {
            return $next($request);
        }
        $address = $request->server->get('REQUEST_URI');
        // The method the router would use must be the one sent: a POST that asks for another by a header or a
        // field is none of the three.
        if ($request->getMethod() === $request->getRealMethod() && PlainHttp::isOne($request->getRealMethod(), is_string($address) ? $address : '')) {
            return $next($request);
        }

        return new RefusalResponse(StandardRefusals::httpsRequired());
    }
}
