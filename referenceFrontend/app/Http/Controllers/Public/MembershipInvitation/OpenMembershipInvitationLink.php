<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\MembershipInvitation;

use App\ApiClient\ExchangeSinglePurposeLinkRequest;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /membership-invitation?link=…`: where the link in an invitation to take a place on a plan lands
 * (docs/design.md MEM-2, D271, SEC-32). The link's secret is exchanged at once, in the body of a call that
 * carries no person's token, and the browser is sent on to the invitation's page, whose address holds no
 * secret; this address is never kept and sends no referrer (App\Support\SecretFields). The token the exchange
 * gives is kept in this browser's session, apart from a signed-in person's. Opening the link answers nothing:
 * Accept and Decline are presses on that page. A secret that does not work, or a link of another type, is
 * answered at this address with the page that says the invitation no longer works, which calls nothing.
 */
final readonly class OpenMembershipInvitationLink
{
    /** The query's field that carries the link's secret, as the server writes the link. */
    public const string SECRET_FIELD = 'link';

    /** The longest secret passed on. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  LinkApi  $links  The API with no token, for the exchange.
     * @param  LinkTokens  $tokens  Where the token is kept.
     * @param  UrlGenerator  $urls  The pages it leads to.
     * @param  ShowMembershipInvitationNotWorking  $notWorking  The page that says it no longer works, drawn at this address.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private UrlGenerator $urls,
        private ShowMembershipInvitationNotWorking $notWorking,
    ) {}

    /**
     * Exchange the link, and go on to the invitation's page.
     *
     * @param  Request  $request  The request, whose query holds the secret.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $secret = $request->query->all()[self::SECRET_FIELD] ?? null;
        if (! is_string($secret) || $secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return ($this->notWorking)();
        }
        $exchanged = $this->links->client(null)->exchangeSinglePurposeLink(new ExchangeSinglePurposeLinkRequest($secret));
        if ($exchanged instanceof Refusal || $exchanged->type !== SinglePurposeLinkType::MembershipInvitation) {
            return ($this->notWorking)();
        }
        $this->tokens->keep($exchanged);

        return new RedirectResponse($this->urls->route('membershipInvitation.show', ['membershipInvitationId' => $exchanged->recordId], false), 303);
    }
}
