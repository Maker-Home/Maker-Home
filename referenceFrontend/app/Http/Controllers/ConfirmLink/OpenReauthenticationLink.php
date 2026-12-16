<?php

declare(strict_types=1);

namespace App\Http\Controllers\ConfirmLink;

use App\ApiClient\ApiClient;
use App\ApiClient\OpenReauthenticationLinkRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\ConfirmLink\ReauthenticationLinks;
use App\Services\SignIn\SignedInSession;
use App\Support\Api\ShownRefusal;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\ConfirmLink\LinkLanding;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /confirm/link?secret=…`: where a reauthentication's emailed link lands on the frontend
 * (docs/design.md SEC-59, SEC-20, R91, `openReauthenticationLink`). The link's secret arrives in the query
 * once, is passed on to the API in the body of the call, and the browser is sent on at once, whatever
 * became of it, to this address with no query, which holds no secret and draws what became of it
 * ({@see ShowOpenedReauthenticationLink}). So no page is ever drawn at the address with the secret and no
 * link on a page can carry it on as a referrer; the session never keeps that address
 * (App\Support\SecretFields), and what the landing found is kept for the next page with no secret in it
 * ({@see ReauthenticationLinks::keepLanding()}). Opening gives nothing: the press on the next page gives
 * the reauthentication.
 *
 * No failure draws a page at the address with the secret either: a page drawn there would hold it, in the
 * way back to it that a layout offers. An answer the client cannot read, or any other failure of the call,
 * is reported as any failure is and lands as a refusal the next page shows.
 *
 * It stands outside the signed-in door, which would keep the whole address to come back to, and answers for
 * itself a browser that is not signed in: the link is to be opened where the person is signed in, and
 * nothing is asked of the API. A browser signed in to another session than the one that asked is told the
 * same (`signInNeeded`), and its own sign-in is left as it is.
 */
final readonly class OpenReauthenticationLink
{
    /** The query field the link carries its secret in. */
    public const string SECRET_FIELD = 'secret';

    /** The longest secret the API takes. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  ApiClient  $api  The API, which opens the link.
     * @param  SignedInSession  $session  Whether anyone is signed in in this browser.
     * @param  CurrentPerson  $person  Who is signed in, whom the opened link belongs to.
     * @param  ReauthenticationLinks  $links  Where what the landing found is kept.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  UrlGenerator  $urls  The next page's address.
     * @param  ExceptionHandler  $failures  Where a failure of the call is reported.
     * @param  ShowOpenedReauthenticationLink  $page  This address with no secret: what the last landing found.
     */
    public function __construct(
        private ApiClient $api,
        private SignedInSession $session,
        private CurrentPerson $person,
        private ReauthenticationLinks $links,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private ExceptionHandler $failures,
        private ShowOpenedReauthenticationLink $page,
    ) {}

    /**
     * Open the link and send the browser on, or, with no secret in the query, draw what the last landing found.
     *
     * @param  Request  $request  The landing, with the secret in its query.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        if (! $request->query->has(self::SECRET_FIELD)) {
            return ($this->page)();
        }
        $secret = $request->query->all()[self::SECRET_FIELD] ?? null;
        $this->links->keepLanding($this->land(is_string($secret) ? $secret : ''));

        return new RedirectResponse($this->urls->route('confirmLink.land', [], false), 303);
    }

    /**
     * What becomes of the link.
     *
     * @param  string  $secret  The link's secret as it arrived; empty when none did.
     */
    private function land(#[\SensitiveParameter] string $secret): LinkLanding
    {
        if ($secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return new LinkLanding(LandingOutcome::NotWorking);
        }
        if (! $this->session->isSignedIn()) {
            return new LinkLanding(LandingOutcome::Elsewhere);
        }
        try {
            $opened = $this->api->openReauthenticationLink(new OpenReauthenticationLinkRequest($secret));
        } catch (\Throwable $failure) {
            $this->failures->report($failure);

            return new LinkLanding(LandingOutcome::Refused, refusal: ShownRefusal::of(PortalRefusals::unreadable()));
        }
        if ($opened instanceof Refusal) {
            return match ($opened->error->code) {
                RefusalCode::LinkNotWorking->value => new LinkLanding(LandingOutcome::NotWorking),
                RefusalCode::SignInNeeded->value => new LinkLanding(LandingOutcome::Elsewhere),
                default => new LinkLanding(LandingOutcome::Refused, refusal: $this->refusals->forPerson($opened, 'openReauthenticationLink')),
            };
        }
        $personId = $this->person->id();
        if ($personId === null) {
            return new LinkLanding(LandingOutcome::Refused, refusal: ShownRefusal::of(PortalRefusals::unreadable()));
        }

        return LinkLanding::opened($opened, $personId);
    }
}
