<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Providers\SignInServiceProvider;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Http\Request;

/**
 * Where a link of the sign-in pages lands (docs/design.md API-13, SEC-20, OPS-31): decided once, here. A
 * link lands where it was asked from. Asked through a first-party frontend's call, it lands on that
 * frontend's origin ({@see FirstPartyLanding}). Asked on the server's pages, it lands on the first-party
 * frontend that sent the browser there, at the origin of the return address the browser's sign-in state
 * holds ({@see sentFrom()}). Caused by any other call through a first-party frontend's key, for the
 * caller or for another person, an admin's change, a joining or a typed address for messages among them,
 * it lands on that frontend too ({@see FirstPartyLanding}). A link no call caused, of the command line or
 * a scheduled job, or caused through no first-party frontend's key, lands on the first-party frontend on
 * file ({@see FrontendHome}), and on the server's own page only while no first-party frontend is
 * registered. Every link lands at the one path a frontend has for links,
 * {@see SignInPagesAddresses::FRONTEND_LINK}, and the frontend draws its page by its type.
 *
 * The origin a link was asked from may have been kept in a job's data until the worker sends the link, so
 * it is checked again when the landing is made: it counts only while it is still the origin of a return
 * address of a registered client that a live marked key names ({@see FrontendHome::isFirstParty()}). One
 * whose key was revoked or whose client was removed meanwhile, or that is not an origin at all, is passed
 * over for the frontend on file. Read each time, never stored.
 */
final readonly class LinkLandings
{
    /**
     * @param  FrontendHome  $home  The first-party frontend on file.
     */
    public function __construct(private FrontendHome $home) {}

    /**
     * Where a link lands.
     *
     * @param  ?string  $askedFrom  The origin the link was asked from: of the first-party frontend whose
     *                              marked key made the call that caused it ({@see FirstPartyLanding}), or
     *                              that sent the browser to the server's pages where it was asked
     *                              ({@see sentFrom()}); null where nothing did: the command line, a
     *                              scheduled job, a call through no first-party frontend's key.
     * @return ?string The landing on a frontend, as {@see SignInPagesAddresses::frontendLanding()} gives it,
     *                 to put the link's secret on ({@see SignInPagesAddresses::landedAt()}); null for the
     *                 server's own page, while no first-party frontend is registered.
     */
    public function landing(?string $askedFrom): ?string
    {
        $origin = $askedFrom !== null && $this->home->isFirstParty($askedFrom) ? $askedFrom : $this->home->origin();

        return $origin === null ? null : SignInPagesAddresses::frontendLanding($origin, SignInPagesAddresses::FRONTEND_LINK);
    }

    /**
     * The origin of the first-party frontend that sent a browser to the server's sign-in pages: the
     * authorization request the browser's sign-in state holds, its client and its return address, while
     * that client is a first-party frontend and registered that address exactly. Null where the browser
     * came by no such request, or its client is not first-party.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @return ?string As `https://host[:port]`, with no path.
     */
    public function sentFrom(Request $request): ?string
    {
        $intended = $request->session()->get(SignIns::INTENDED);
        if (! is_string($intended)) {
            return null;
        }
        $host = parse_url($intended, PHP_URL_HOST);
        if (($host !== null && $host !== $request->getHost()) || ltrim((string) parse_url($intended, PHP_URL_PATH), '/') !== SignInServiceProvider::AUTHORIZATION_ADDRESS) {
            return null;
        }
        parse_str((string) parse_url($intended, PHP_URL_QUERY), $query);
        $clientId = $query['client_id'] ?? null;
        $returnAddress = $query['redirect_uri'] ?? null;

        return is_string($clientId) && is_string($returnAddress) ? $this->home->originOf($clientId, $returnAddress) : null;
    }
}
