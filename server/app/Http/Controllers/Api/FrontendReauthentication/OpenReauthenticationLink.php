<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendReauthentication;

use App\Http\Requests\FrontendReauthentication\OpenReauthenticationLinkRequest;
use App\Http\Resources\FrontendReauthentication\OpenedReauthenticationLink;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Refusal;

/**
 * Open a reauthentication's emailed link, as the frontend's landing page passes its secret on (docs/design.md
 * SEC-59, SEC-20, R91): it is kept in the browser's session for the press, and the answer says what is
 * about to be done. Opening gives nothing.
 *
 * A link that is used, has run out, was never given or is for another type is `linkNotWorking`; one whose
 * reauthentication waits on a sign-in session this browser is not signed in to is `signInNeeded`, so the page says
 * to open it where the person is signed in. Every rule of it is {@see Reauthenticating}'s.
 */
final readonly class OpenReauthenticationLink
{
    /**
     * @param  Reauthenticating  $reauthenticating  Opens the link.
     * @param  ReauthenticationWords  $words  What the reauthentication is for.
     */
    public function __construct(
        private Reauthenticating $reauthenticating,
        private ReauthenticationWords $words,
    ) {}

    /**
     * Open it.
     *
     * @param  OpenReauthenticationLinkRequest  $request  The link's secret.
     * @return OpenedReauthenticationLink|Refusal A refusal with code `linkNotWorking` or `signInNeeded`.
     */
    public function __invoke(OpenReauthenticationLinkRequest $request): OpenedReauthenticationLink|Refusal
    {
        $opened = $this->reauthenticating->openLink($request, $request->secret())->result;
        if ($opened instanceof Refusal) {
            return $opened;
        }

        return new OpenedReauthenticationLink($opened->publicId(), $this->words->action($opened), $this->words->records($opened));
    }
}
