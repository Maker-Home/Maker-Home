<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The permissions an operation's own code asks a second time, and those no path names because only a field, a
 * report or a page reads them (docs/design.md API-10, PRM-11): declared on its route so the contract carries
 * them and the catalogue holds each. Declared as `AlsoAsks::using('events.event.create')`.
 *
 * It enforces nothing and passes the request on: the operation's own code asks each of the permission function
 * alone, with no step of a token's scope.
 */
final readonly class AlsoAsks
{
    /**
     * The declaration of the keys an operation also asks.
     *
     * @param  string  ...$keys  The keys, as `area.resource.action` or `area.resource.mine.action`.
     */
    public static function using(string ...$keys): string
    {
        return self::class.':'.implode(',', $keys);
    }

    /**
     * Pass the request on: the operation's own code asks.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  ...$keys  The keys declared, which nothing here reads.
     */
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        return $next($request);
    }
}
