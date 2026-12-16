<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SignInSecurity;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\Reauthentications;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\SecurityForms;
use App\Support\Admin\RespondsWith;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/security/password/link` and `POST /portal/security/sign-in-address/link`: email the person
 * a link that gives the reauthentication their form's page asks, where the ways the server offered include
 * one (docs/design.md SEC-59, R91, `sendReauthenticationLink`), for a person who has no second factor. The reauthentication
 * is begun again for the form's operation, which answers the reauthentication the page began while it waits, and the
 * link is sent for it. The page is then kept as one that waits for that reauthentication ({@see Reauthentications::pageWaitsForLink()}),
 * which the link's pages find by the reauthentication's id, so the link, opened in this browser, lands on the
 * frontend's page for it, whose Confirm gives the reauthentication and opens the form's page again; the person sends
 * the change from there, which the reauthentication given lets through while it counts. Nothing the form holds goes
 * with this press or is kept: only the page's address and the reauthentication's id wait.
 */
#[RespondsWith(PageReason::ConfirmItIsYou)]
final readonly class SendReauthenticationLink
{
    /** The route's default that names the form's page it comes back to. */
    public const string PAGE = 'page';

    /**
     * The form's page each route comes back to, the form's name on it, and the operation its reauthentication is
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
     * @param  PortalPerson  $person  Whose reauthentication it is.
     * @param  SecurityForms  $forms  Begins the reauthentication, and where the browser goes next.
     * @param  Reauthentications  $reauthentications  Keeps the page as one that waits for the reauthentication.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private SecurityForms $forms,
        private Reauthentications $reauthentications,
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
        $reauthentication = $this->forms->begin($operationId, $token->person->id);
        if ($reauthentication instanceof Refusal) {
            return $this->forms->back($request, $this->forms->shown($reauthentication, 'beginReauthentication'), $form, $backTo);
        }
        $sent = $this->api->sendReauthenticationLink($reauthentication->id);
        if ($sent instanceof Refusal) {
            return $this->forms->back($request, $this->forms->shown($sent, 'sendReauthenticationLink'), $form, $backTo);
        }
        $pagePath = $this->urls->route($routeName, [], false);
        $this->reauthentications->pageWaitsForLink($reauthentication, $operationId, ['personId' => $token->person->id], $pagePath);

        return $this->forms->done($backTo, 'Link sent', 'We emailed you a link. Open it in this browser and press Confirm. This page then opens again, and you can make your change.');
    }
}
