<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SignInSecurity;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FreshProofs;
use App\Services\ConfirmLink\ProofLinks;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\SecurityForms;
use App\Support\ConfirmLink\LinkWaitingForm;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/security/password/link` and `POST /portal/security/signInAddress/link`: email the person
 * a link that gives the fresh proof their form's page asks, where the ways the server offered include
 * one (docs/design.md SEC-59, R91, `sendFreshProofLink`), for a person who has no second factor. The proof
 * is begun again for the form's operation, which answers the proof the page began while it waits, and the
 * link is sent for it. The page is then kept as one that waits for that proof ({@see FreshProofs::pageWaitsForLink()})
 * and named to the link's pages ({@see ProofLinks}), so the link, opened in this browser, lands on the
 * frontend's page for it, whose Confirm gives the proof and opens the form's page again; the person sends
 * the change from there, which the proof given lets through while it counts. Nothing the form holds goes
 * with this press or is kept: only the page's address and the proof's id wait.
 */
final readonly class SendProofLink
{
    /** The route's default that names the form's page it comes back to. */
    public const string PAGE = 'page';

    /**
     * The form's page each route comes back to, the form's name on it, and the operation its proof is
     * for, by the route's default.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const array PAGES = [
        ChangePassword::FORM => ['portal.security.password', ChangePassword::FORM, ChangePassword::OPERATION],
        ChangeSignInAddress::FORM => ['portal.security.signInAddress', ChangeSignInAddress::FORM, ChangeSignInAddress::OPERATION],
    ];

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose proof it is.
     * @param  SecurityForms  $forms  Begins the proof, and where the browser goes next.
     * @param  FreshProofs  $proofs  Keeps the page as one that waits for the proof.
     * @param  ProofLinks  $links  Names the page to the link's pages.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private SecurityForms $forms,
        private FreshProofs $proofs,
        private ProofLinks $links,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the link, and back to the form's page, which says so.
     *
     * @param  Request  $request  The press.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $request->route(self::PAGE);
        [$routeName, $form, $operationId] = self::PAGES[is_string($page) && isset(self::PAGES[$page]) ? $page : ChangePassword::FORM];
        $backTo = $this->urls->route($routeName);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->forms->back($request, $this->forms->shown($token ?? PortalRefusals::unreadable(), 'readCurrentToken'), $form, $backTo);
        }
        $proof = $this->forms->begin($operationId, $token->personId);
        if ($proof instanceof Refusal) {
            return $this->forms->back($request, $this->forms->shown($proof, 'beginFreshProof'), $form, $backTo);
        }
        $sent = $this->api->sendFreshProofLink($proof->id);
        if ($sent instanceof Refusal) {
            return $this->forms->back($request, $this->forms->shown($sent, 'sendFreshProofLink'), $form, $backTo);
        }
        $pagePath = $this->urls->route($routeName, [], false);
        $state = $this->proofs->pageWaitsForLink($proof, $operationId, ['personId' => $token->personId], $pagePath);
        $this->links->keepWaiting(new LinkWaitingForm($proof->id, $state, 'GET', $pagePath, $token->personId));

        return $this->forms->done($backTo, 'A link was sent to your email address. Open it in this browser and press Confirm on the page it opens. This page then opens again: send the change from it.');
    }
}
