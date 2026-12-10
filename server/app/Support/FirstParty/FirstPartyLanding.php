<?php

declare(strict_types=1);

namespace App\Support\FirstParty;

use App\Services\SignInPages\LinkLandings;
use Illuminate\Http\Request;

/**
 * The first-party frontend a link caused by a call lands on (docs/design.md API-13, SEC-20): the origin of
 * the frontend whose marked key made the call, as the first-party step kept it ({@see FirstPartyCall::ORIGIN_ATTRIBUTE}),
 * or none for a call that did not come through that step, as every call of the server's pages is, whose
 * origin is read from the browser's sign-in state ({@see LinkLandings::sentFrom()}). The one place a part
 * reads the stated origin for a link; where the link then lands is {@see LinkLandings}.
 */
final readonly class FirstPartyLanding
{
    /**
     * The origin a link caused by this call lands on.
     *
     * @param  Request  $request  The call.
     * @return ?string The frontend's origin as text, scheme, host and any port; null where the call came
     *                 through no marked key.
     */
    public static function of(Request $request): ?string
    {
        $origin = $request->attributes->get(FirstPartyCall::ORIGIN_ATTRIBUTE);

        return is_string($origin) ? $origin : null;
    }
}
