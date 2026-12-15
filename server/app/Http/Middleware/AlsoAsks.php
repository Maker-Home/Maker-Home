<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Catalogue\Relationship;
use App\Enums\Permissions\BuiltInHolder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The permissions an operation's own code asks a second time, and those no path names because only a field, a
 * report or a page reads them (docs/design.md API-10, PRM-11): declared on its route so the contract carries
 * them and the catalogue holds each. Declared as `AlsoAsks::using('events.session.create')`.
 *
 * It enforces nothing and passes the request on: the operation's own code asks each of the permission function
 * alone, with no step of a token's scope.
 */
final readonly class AlsoAsks
{
    /**
     * The declaration of the keys an operation also asks.
     *
     * @param  string  ...$keys  The keys, as `area.resource.action` or `area.resource.mine.action`, a mine key no
     *                           path names with whom it is built in for ({@see builtIn()}).
     */
    public static function using(string ...$keys): string
    {
        return self::class.':'.implode(',', $keys);
    }

    /**
     * A mine key that no path names, with whom it is built in for, to name among {@see using()}'s keys:
     * `AlsoAsks::using('events.session.view', AlsoAsks::builtIn('events.session.mine.view', Relationship::Audience))`.
     * A mine key has no holders but those its operations name, so one only a second ask names names them here.
     *
     * @param  string  $key  The mine key, as `area.resource.mine.action`.
     * @param  Relationship|BuiltInHolder  ...$for  Whom it is built in for, any one of whom holds it.
     */
    public static function builtIn(string $key, Relationship|BuiltInHolder ...$for): string
    {
        return $key.'='.implode('+', array_map(static fn (Relationship|BuiltInHolder $holder): string => $holder->value, $for));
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
