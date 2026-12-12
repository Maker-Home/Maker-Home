<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignInLinks;

use App\Enums\SignInPages\LinkType;
use App\Http\Requests\FrontendSignInLinks\OpenSignInLinkRequest;
use App\Http\Resources\FrontendSignInLinks\OpenedSignInLink;
use App\Services\SignInPages\SignInFlows;
use App\Support\Refusal;
use App\Support\SignInPages\LinkDetails;
use App\Support\SignInPages\LinkOpened;

/**
 * Open a link of the sign-in pages that landed on a first-party frontend (docs/design.md API-13, SEC-14,
 * SEC-20, SEC-32, MEM-4, MEM-21, OPS-31, R96, R191): a sign-in, reset or set-up link, the link that
 * confirms a new sign-in address or undoes a change of it, or the link that confirms an address for
 * messages. The frontend passes on the secret the link's address carried, and draws the page of the
 * link's type from the answer, under an address that carries none. Opening never acts. A link that still
 * works is kept in the browser's session, for a press in the same browser, and the answer says what its
 * page says: whose it is, whose sign-in a press would replace here, the address a confirming link names,
 * and for a link that sets a password the password's least length and whether the person's second factor
 * is given first. It answers too an id for this opening, which the press or the new password names:
 * opening another link in the browser replaces it.
 *
 * A link that was never given, has been used, has run out, is a reauthentication's, or names a person who
 * may no longer sign in is answered `linkNotWorking`, the same for each; the undo's link and the link for
 * messages name nobody, and whether their person may still sign in is asked at the press, as on the
 * server's pages. Opening is the flow's ({@see SignInFlows::openLink()}), which the server's pages run too.
 */
final readonly class OpenSignInLink
{
    /** The types a frontend opens: every type a mailbox or a terminal gives but a reauthentication's two. */
    private const array OPENED = [LinkType::SignIn, LinkType::Reset, LinkType::SetUp, LinkType::SignInAddress, LinkType::UndoSignInAddress, LinkType::MessageAddress];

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
        $opened = $this->flows->openLink($request, $request->secret(), ...self::OPENED);
        if (! $opened instanceof LinkOpened) {
            return $opened;
        }
        $details = $this->flows->getOpenedDetails($request, $opened->type);

        return $details instanceof LinkDetails ? OpenedSignInLink::of($details, $opened->openingId) : $details;
    }
}
