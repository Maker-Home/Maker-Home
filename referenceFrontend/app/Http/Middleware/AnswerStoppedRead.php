<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\QuietReadStop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answer of a quiet read that stopped ({@see QuietReadStop}): whatever the page made of its calls,
 * a read whose token ran out, whose sign-in ended, or whose call was refused for a second factor or a
 * reauthentication is answered as the stop, so no redirect and no page with a dialog reaches the script
 * (docs/design.md SEC-21). It stands in the web group straight after the session step
 * ({@see StartBrowserSession}), so every step inside it, the page's own included, has run first.
 */
final readonly class AnswerStoppedRead
{
    /**
     * Answer the stop where the request's read stopped, and otherwise the answer as it came.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        return QuietReadStop::isNoted($request) ? QuietReadStop::answer() : $response;
    }
}
