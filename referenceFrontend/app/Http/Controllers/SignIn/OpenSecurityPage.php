<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Support\FrontendWiring;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /signInAndSecurity`: the way from every signed-in layout to the server's own security page, where
 * a person changes their password, their sign-in address and their second factor and nowhere else
 * (docs/design.md SEC-2, POR-16, API-13; the contract's `x-signInPages.signInAndSecurity`). The address
 * carries the frontend's client id and its one return address from the sign-in pages, which it
 * registers exactly; the page the person was on (`returnTo`, a path on the frontend) waits in the
 * session, and the return address goes on to it.
 */
final readonly class OpenSecurityPage
{
    /** The session key of the page to go back to from the security page. */
    public const string RETURN_KEY = 'signIn.securityReturnsTo';

    /** The server's security page, under the sign-in pages' address. */
    public const string SERVER_PATH = '/signIn/security';

    /**
     * @param  FrontendWiring  $wiring  The sign-in pages' address and the client's id.
     * @param  UrlGenerator  $urls  The return address.
     * @param  Session  $session  Where the page to go back to waits.
     */
    public function __construct(
        private FrontendWiring $wiring,
        private UrlGenerator $urls,
        private Session $session,
    ) {}

    /**
     * Send the browser to the server's security page.
     *
     * @param  Request  $request  The request, with the page to come back to in `returnTo`.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $returnTo = $request->query('returnTo');
        $this->session->put(self::RETURN_KEY, is_string($returnTo) && self::isLocalPath($returnTo) ? $returnTo : '/');

        return new RedirectResponse($this->wiring->signInUrl().self::SERVER_PATH.'?'.http_build_query([
            'client' => $this->wiring->clientId(),
            'returnAddress' => $this->urls->route('freshProof.return'),
        ], '', '&', PHP_QUERY_RFC3986), 303);
    }

    /**
     * Whether an address is a path on the frontend, and not one that leads to another host.
     *
     * @param  string  $address  The address.
     */
    private static function isLocalPath(string $address): bool
    {
        return str_starts_with($address, '/') && ! str_starts_with($address, '//') && ! str_contains($address, '\\') && preg_match('/[\x00-\x1f]/', $address) !== 1;
    }
}
