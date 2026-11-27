<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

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
 * `GET /lists/confirm?secret=…` and `GET /lists/manage?secret=…`: where the two links of a mailing list's
 * emails land (docs/design.md MSG-5, SEC-32, SEC-14): the link that confirms a sign-up, and the link that
 * manages an address's lists. The link's secret is exchanged at once, in the body of a call that carries
 * no person's token, and the browser is sent on to the link's page, whose address holds no secret; this
 * address is never kept and sends no referrer (App\Support\SecretFields). The token the exchange gives is
 * kept in this browser's session on the frontend's server, apart from a signed-in person's, and the
 * link's page calls with it. Opening the link changes nothing: what it does is a press on that page. A
 * secret that does not work, or a link of another type, leads to the page that says the link does not work.
 */
final readonly class OpenListLink
{
    /** The query's field that carries the link's secret, as the server writes the link. */
    public const string SECRET_FIELD = 'secret';

    /** The route's default that names which of the two links the landing is for. */
    public const string TYPE = 'linkType';

    /** The longest secret passed on. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  LinkApi  $links  The API with no token, for the exchange.
     * @param  LinkTokens  $tokens  Where the token is kept.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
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
     * @param  Request  $request  The request, whose query holds the secret and whose route names the link's type.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $named = $request->route()?->defaults[self::TYPE] ?? null;
        $type = is_string($named) ? SinglePurposeLinkType::tryFrom($named) : null;
        $secret = $request->query->all()[self::SECRET_FIELD] ?? null;
        $notWorking = new RedirectResponse($this->urls->route('lists.notWorking', [], false), 303);
        if ($type === null || ! is_string($secret) || $secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return $notWorking;
        }
        $exchanged = $this->links->client(null)->exchangeSinglePurposeLink(new ExchangeSinglePurposeLinkRequest($secret));
        if ($exchanged instanceof Refusal) {
            return $this->outcome->refusedShown($request, $this->refusals->forPerson($exchanged, 'exchangeSinglePurposeLink'), null, $notWorking->getTargetUrl(), []);
        }
        if ($exchanged->type !== $type) {
            return $notWorking;
        }
        $this->tokens->keep($exchanged);

        return new RedirectResponse($type === SinglePurposeLinkType::ConfirmSubscription
            ? $this->urls->route('lists.confirmation', ['requestId' => $exchanged->recordId], false)
            : $this->urls->route('lists.address', ['addressId' => $exchanged->recordId], false), 303);
    }
}
