<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\ExchangeSinglePurposeLinkRequest;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /registrations/manage?secret=…` and `GET /registrations/confirmAddress?secret=…`: where the two
 * links in a registration's confirmation land (docs/design.md EVT-4, SEC-32). The link's secret is
 * exchanged at once, in the body of a call that carries no person's token, and the browser is sent on to
 * the registration's page or to the page that confirms the address, whose addresses hold no secret; this
 * address is never kept and sends no referrer (App\Support\SecretFields). The token the exchange gives is
 * kept in this browser's session, apart from a signed-in person's, and the next page calls with it.
 * Opening a link does nothing more: canceling and confirming are each a press on the page it leads to. A
 * secret that does not work, or a link of another type, leads to the page that says the link no longer
 * works.
 */
final readonly class OpenRegistrationLink
{
    /** The query's field that carries the link's secret, as the server writes the link. */
    public const string SECRET_FIELD = 'secret';

    /** The route's default that says which link it lands. */
    public const string TYPE = 'linkType';

    /** The longest secret passed on. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  LinkApi  $links  The API with no token, for the exchange.
     * @param  LinkTokens  $tokens  Where the token is kept.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  Back to the page that says the link no longer works, with the refusal.
     * @param  UrlGenerator  $urls  The pages it leads to.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Exchange the link, and go on to its page.
     *
     * @param  Request  $request  The request, whose query holds the secret.
     * @param  string  $linkType  The type of link this address lands, from the route: manageRegistration
     *                            or confirmRegistrationAddress.
     */
    public function __invoke(Request $request, string $linkType): RedirectResponse
    {
        $secret = $request->query->all()[self::SECRET_FIELD] ?? null;
        $notWorking = new RedirectResponse($this->urls->route('registrationLinks.notWorking', [], false), 303);
        $expected = SinglePurposeLinkType::tryFrom($linkType);
        if ($expected === null || ! is_string($secret) || $secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return $notWorking;
        }
        $exchanged = $this->links->client(null)->exchangeSinglePurposeLink(new ExchangeSinglePurposeLinkRequest($secret));
        if ($exchanged instanceof Refusal) {
            return $this->outcome->refusedShown($request, $this->refusals->forPerson($exchanged, 'exchangeSinglePurposeLink'), null, $this->urls->route('registrationLinks.notWorking', [], false), []);
        }
        if ($exchanged->type !== $expected) {
            return $notWorking;
        }
        $this->tokens->keep($exchanged);
        $page = $expected === SinglePurposeLinkType::ManageRegistration ? 'registrationLinks.show' : 'registrationLinks.address';

        return new RedirectResponse($this->urls->route($page, ['eventRegistrationId' => $exchanged->recordId], false), 303);
    }
}
