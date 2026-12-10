<?php

declare(strict_types=1);

namespace App\Support\FirstParty;

use App\Contracts\ActorContext;
use App\Services\SignInPages\FrontendHome;
use App\Services\SignInPages\LinkLandings;
use Illuminate\Http\Request;

/**
 * The first-party frontend a link caused by a call lands on (docs/design.md API-13, SEC-20): every link a
 * call causes, for the caller or, as an admin's, for another person, lands on the frontend that made the
 * call. The one place a part reads it; where the link then lands is {@see LinkLandings}, which checks the
 * origin again when the link is sent.
 *
 * A call of a first-party operation states the frontend's own origin, which the first-party step checked
 * and kept ({@see FirstPartyCall::ORIGIN_ATTRIBUTE}). Any other call through a frontend's key lands on the
 * origin it stated for itself, where that passed the check against the client its live marked key names
 * when the call came in, and otherwise on that client's home ({@see FrontendHome::originThrough()}). The
 * actor of the call names the key and the checked origin, so a part deep in an operation reads them
 * without the request, and a job pushed in the call carries them on to its worker's actor. A call through
 * an app whose key lacks the mark, or through no key, names no frontend, and its link lands on the
 * frontend on file. So does work no call caused: a scheduled job and the command line, whose actors name
 * no frontend. A hook's listener reads what the hook kept ({@see through()}). The server's pages are read
 * from the browser's sign-in state instead ({@see LinkLandings::sentFrom()}).
 */
final readonly class FirstPartyLanding
{
    /**
     * @param  ActorContext  $actors  Who is acting, with the frontend the call came through.
     * @param  FrontendHome  $home  The home of the frontend a key names.
     */
    public function __construct(
        private ActorContext $actors,
        private FrontendHome $home,
    ) {}

    /**
     * The origin a link caused by this call lands on.
     *
     * @param  Request  $request  The call.
     * @return ?string The frontend's origin as text, scheme, host and any port; null where the call came
     *                 through no live marked key.
     */
    public function of(Request $request): ?string
    {
        $stated = $request->attributes->get(FirstPartyCall::ORIGIN_ATTRIBUTE);

        return is_string($stated) ? $stated : $this->current();
    }

    /**
     * The origin a link caused by the work now acting lands on: of the frontend the call being answered,
     * or the call a job was pushed in, came through.
     *
     * @return ?string The frontend's origin as text; null where no call through such a key is acting.
     */
    public function current(): ?string
    {
        $actor = $this->actors->current();

        return $this->through($actor?->frontendKeyId, $actor?->frontendOrigin);
    }

    /**
     * The origin of the frontend a call came through: the origin it stated, checked when the call came in,
     * else the home of the client its key names, while that is a live marked key whose client is registered.
     *
     * @param  ?string  $keyId  The public id of the frontend's key a call came through; null for none.
     * @param  ?string  $checkedOrigin  The origin it stated, as the check passed it; null for none.
     * @return ?string The frontend's origin as text; null for none.
     */
    public function through(?string $keyId, ?string $checkedOrigin = null): ?string
    {
        if ($keyId === null) {
            return null;
        }

        return $checkedOrigin ?? $this->home->originThrough($keyId);
    }
}
