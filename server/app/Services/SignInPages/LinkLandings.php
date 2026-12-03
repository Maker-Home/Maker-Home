<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Support\FirstParty\FirstPartyLanding;
use App\Support\SignInPages\SignInPagesAddresses;

/**
 * Where a link of the sign-in pages lands (docs/design.md API-13, SEC-20, OPS-31): decided once, here. On
 * the first-party frontend whose marked key made the call that caused the link, where one did; else on
 * the first-party frontend on file ({@see FrontendHome}); else on the server's own page, which is the
 * landing of last resort, as on a fresh install with no frontend registered. Every link lands at the one
 * path the frontend has for links, {@see SignInPagesAddresses::FRONTEND_LINK}, and the frontend draws its
 * page by its type.
 *
 * The origin a call stated may have been kept in a job's data until the worker sends the link, so it is
 * checked again here when the landing is made: it counts only while it is still the origin of a return
 * address of a registered client that a live marked key names ({@see FrontendHome::isFirstParty()}); one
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
     * @param  ?string  $statedOrigin  The origin of the frontend whose marked key made the call that
     *                                 caused the link ({@see FirstPartyLanding}); null
     *                                 where no such call caused it: an admin's change, a typed address for
     *                                 messages, a joining, the command line, the server's pages.
     * @return ?string The landing on a frontend, as {@see SignInPagesAddresses::frontendLanding()} gives it,
     *                 to put the link's secret on ({@see SignInPagesAddresses::landedAt()}); null for the
     *                 server's own page, while no first-party frontend is registered.
     */
    public function landing(?string $statedOrigin): ?string
    {
        $origin = $statedOrigin !== null && $this->home->isFirstParty($statedOrigin) ? $statedOrigin : $this->home->origin();

        return $origin === null ? null : SignInPagesAddresses::frontendLanding($origin, SignInPagesAddresses::FRONTEND_LINK);
    }
}
