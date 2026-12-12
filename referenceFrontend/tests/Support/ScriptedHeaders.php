<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use App\Services\Api\HttpApiTransport;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Response;

/**
 * What the test transports do with the browser's handle, as the real transport does it
 * ({@see HttpApiTransport}, docs/design.md API-16, D199): a call marked first-party is recorded with the
 * handle it would send, and the handle its answer gives, refusal or not, replaces the browser's in the
 * holder, so the middleware writes it to the browser's cookie. A call that is not marked first-party
 * sends no handle and reads none off its answer. A handle not of the shape the server gives is not kept,
 * as the real transport keeps none.
 *
 * The holder is the one a test names, or else the application's for the request.
 */
final class ScriptedHeaders
{
    /**
     * The headers a call is recorded with: the operation's own, markers included, and for a first-party
     * call the browser's handle where it has one.
     *
     * @param  array<string, string>  $headers  The headers the generated client passed.
     * @param  ?BrowserHandle  $handle  The holder a test named; null for the application's.
     * @return array<string, string>
     */
    public static function sent(array $headers, ?BrowserHandle $handle): array
    {
        if (! self::firstParty($headers)) {
            return $headers;
        }
        $current = self::holder($handle)->current();

        return $current === null ? $headers : [...$headers, HttpApiTransport::BROWSER_HEADER => $current];
    }

    /**
     * The answer a call is given, with the headers scripted for it; for a first-party call, the handle
     * the answer gives is kept in the holder.
     *
     * @param  array<string, string>  $callHeaders  The headers the generated client passed with the call.
     * @param  ?BrowserHandle  $handle  The holder a test named; null for the application's.
     * @param  int  $status  The answer's status.
     * @param  string  $body  The answer's JSON body; empty for none.
     * @param  array<string, string>  $headers  The answer's headers beyond its content type.
     */
    public static function respond(array $callHeaders, ?BrowserHandle $handle, int $status, string $body, array $headers): Response
    {
        $response = new Response(new PsrResponse($status, ['Content-Type' => 'application/json', ...$headers], $body));
        if (self::firstParty($callHeaders)) {
            $given = $response->header(HttpApiTransport::BROWSER_HEADER);
            if ($given !== '') {
                self::holder($handle)->replace($given);
            }
        }

        return $response;
    }

    /**
     * Whether a call is marked first-party by the generated client.
     *
     * @param  array<string, string>  $headers  The headers the generated client passed.
     */
    private static function firstParty(array $headers): bool
    {
        return array_key_exists(ApiTransport::FIRST_PARTY, $headers);
    }

    /**
     * The holder of the browser's handle.
     *
     * @param  ?BrowserHandle  $handle  The holder a test named; null for the application's.
     */
    private static function holder(?BrowserHandle $handle): BrowserHandle
    {
        return $handle ?? Container::getInstance()->make(BrowserHandle::class);
    }
}
