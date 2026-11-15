<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\EnvironmentName;
use App\Support\FrontendWiring;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first step of every request (bootstrap/app.php): in production, a request whose Host is not the
 * host of one of the frontend's own addresses, MH_FRONTEND_ADDRESSES, is answered not found, before
 * anything reads it (docs/design.md API-17, SEC-55). Every absolute link, form action and redirect the
 * frontend draws names the Host of the request, and the web server takes any name on the connector's
 * listener, so without this a sender who made one up would be shown pages that name it. The answer is a
 * plain page that names no host and opens no session. Only the host is compared, in lower case, and
 * never the port, which the front and the web server may each change. A developer's machine and a test
 * run answer any name, the one they are reached by (D202).
 */
final readonly class CheckHost
{
    /** The page for a name that is not the frontend's. */
    public const string PAGE = "There is no page at this address.\n";

    /**
     * @param  FrontendWiring  $wiring  The frontend's own addresses.
     * @param  EnvironmentName  $environment  Where the frontend runs.
     */
    public function __construct(private FrontendWiring $wiring, private EnvironmentName $environment) {}

    /**
     * Let the request through where its Host is one of the frontend's own, or where any name is answered.
     *
     * @param  Request  $request  The request, as it arrived.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     *
     * @throws \RuntimeException In production, when MH_FRONTEND_ADDRESSES is not set or holds what is not
     *                           an address.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->environment !== EnvironmentName::Production || in_array(strtolower($request->getHost()), $this->ownHosts(), true)) {
            return $next($request);
        }

        return new Response(self::PAGE, Response::HTTP_NOT_FOUND, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The hosts of the frontend's own addresses.
     *
     * @return list<string> Each in lower case, as the addresses are kept.
     */
    private function ownHosts(): array
    {
        $hosts = [];
        foreach ($this->wiring->frontendAddresses() as $address) {
            $host = parse_url($address, PHP_URL_HOST);
            if (is_string($host)) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }
}
