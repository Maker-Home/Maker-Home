<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignInLinks;

use App\Enums\SignInPages\LinkKind;
use App\Http\Requests\FrontendSignInLinks\OpenSignInLinkRequest;
use App\Http\Resources\FrontendSignInLinks\OpenedSignInLink;
use App\Services\SignInPages\SignInFlows;
use App\Support\Refusal;
use App\Support\SignInPages\LinkFacts;
use App\Support\SignInPages\LinkOpened;

/**
 * Open a sign-in link or a reset link that landed on a first-party frontend (docs/design.md SEC-20,
 * SEC-32, R96, R191): the frontend passes on the secret the link's address carried, and draws its page
 * from the answer, under an address that carries none. Opening never acts. A link that still works is
 * kept in the browser's session, for a press in the same browser, and the answer says whose it is, whose
 * sign-in a press would replace here, and for a reset link the password's least length and whether the
 * person's second factor is given first. It answers too an id for this opening, which the press or the
 * new password names: opening another link in the browser replaces it.
 *
 * A link that was never given, has been used, has run out, is of another kind, or names a person who may
 * no longer sign in is answered `linkNotWorking`, the same for each. Opening is the flow's
 * ({@see SignInFlows::openLink()}), which the server's pages run too.
 */
final readonly class OpenSignInLink
{
    /**
     * @param  SignInFlows  $flows  Opens the link, and says what it says.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Open it.
     *
     * @param  OpenSignInLinkRequest  $request  The link's secret.
     * @return OpenedSignInLink|Refusal A refusal with code `linkNotWorking`.
     */
    public function __invoke(OpenSignInLinkRequest $request): OpenedSignInLink|Refusal
    {
        $opened = $this->flows->openLink($request, $request->secret(), LinkKind::SignIn, LinkKind::Reset);
        if (! $opened instanceof LinkOpened) {
            return $opened;
        }
        $facts = $this->flows->openedFacts($request, $opened->kind);

        return $facts instanceof LinkFacts ? OpenedSignInLink::of($facts, $opened->openingId) : $facts;
    }
}
