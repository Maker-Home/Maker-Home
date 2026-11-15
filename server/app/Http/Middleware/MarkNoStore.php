<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\NoStoreHeaders;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nothing private is stored along the way (docs/design.md SEC-62): every answer carries
 * `Cache-Control: no-store`, written exactly so. The one answer left as it is, is one its operation has
 * itself marked `public`, which only a public answer may be. Every answer, that one included, also
 * carries `X-Content-Type-Options: nosniff`, so a browser reads it only as the type it says it is and
 * never as a page (SEC-19).
 */
final readonly class MarkNoStore
{
    /**
     * Mark the answer.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response->headers->hasCacheControlDirective('public')) {
            NoStoreHeaders::apply($response);
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
