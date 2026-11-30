<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\Request;

/**
 * Plain HTTP for legacy hardware (docs/design.md SEC-68, SEC-54): the one home of the three calls the
 * server takes over plain HTTP, and of the rule that says which requests are held to it.
 *
 * This is not secure, it is known not to be, and it is kept only until the legacy hardware is removed.
 *
 * A request that came with no TLS is taken whole only on a listener the web server names `direct`, which
 * it says in `MH_LISTENER` and no caller can set: the one inside the containers, by which a frontend
 * reaches the API, and a development machine's. Any other request with no TLS, under another name or
 * under none, is held to the rule for legacy hardware, so a listener whose name is lost closes to the
 * three calls and never takes the whole API. Whether a request came with TLS is the web server's `HTTPS`
 * parameter, which no caller can set either; a request on the connector's listener is marked secure, or
 * sent to the https address, before this is asked.
 */
final readonly class PlainHttp
{
    /** What the web server sets `MH_LISTENER` to on a listener that takes plain HTTP whole. */
    public const string DIRECT_LISTENER = 'direct';

    /**
     * The three calls taken over plain HTTP, each its method and its address exactly as sent: the access
     * check, the read of who is calling and the health report (ACC-8, HW-7, HW-15).
     *
     * @var list<array{0: string, 1: string}>
     */
    public const array CALLS = [
        ['POST', '/api/v1/access/check'],
        ['GET', '/api/v1/integrationKeys/current'],
        ['PUT', '/api/v1/hardware/current/health'],
    ];

    /**
     * Whether a request is held to the rule for legacy hardware: it came with no TLS on a listener not
     * named `direct`.
     *
     * @param  Request  $request  The request, as it arrived.
     */
    public static function holds(Request $request): bool
    {
        $https = $request->server->get('HTTPS');
        $secure = is_string($https) && $https !== '' && strtolower($https) !== 'off';

        return ! $secure && $request->server->get('MH_LISTENER') !== self::DIRECT_LISTENER;
    }

    /**
     * Whether a method and an address, as sent, are exactly one of the three calls, compared byte for
     * byte: another path, another method, an encoded, dotted or doubled form, a trailing slash or any
     * query string is none of them.
     *
     * @param  string  $method  The method as sent.
     * @param  string  $address  The request's address as sent, whole, its query string included.
     */
    public static function isOne(string $method, string $address): bool
    {
        foreach (self::CALLS as [$taken, $path]) {
            if ($method === $taken && $address === $path) {
                return true;
            }
        }

        return false;
    }
}
