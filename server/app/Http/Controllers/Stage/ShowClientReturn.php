<?php

declare(strict_types=1);

namespace App\Http\Controllers\Stage;

use Illuminate\Http\Response;

/**
 * The browser stage's stand-in for the return address of a client that is not first-party,
 * `GET /stage/clientReturns/{name}` (docs/codingStandards.md, Browser tests): a spec that plays such a
 * client registers an address here, and the browser the server sends back to it with a code and a state
 * lands on a plain page, as it would at the client, so nothing leaves the stage and nothing answers not
 * found. The page reads nothing of the request: the spec reads the code and the state from the address
 * the browser holds. Its route exists in the testing environment alone (App\Providers\StageServiceProvider).
 */
final readonly class ShowClientReturn
{
    /** The page every return lands on. */
    public const string PAGE = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Back at the client</title></head><body><p>Back at the client.</p></body></html>';

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response(self::PAGE, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
