<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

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
 * `GET /pay?link=…`: where the link in a message about a failed payment lands (docs/design.md PAY-24,
 * SEC-32, D130; decision 57 of the phase 2 plan). The link's secret is exchanged at once, in the body of a
 * call that carries no person's token, and the browser is sent on to the case's page, whose address holds
 * no secret; this address is never kept and sends no referrer (App\Support\SecretFields). The token the
 * exchange gives is kept in this browser's session, apart from a signed-in person's, and the case's page
 * calls with it. Opening the link does nothing more: paying is a press on that page. A secret that does
 * not work, or a link that is not one to pay with, leads to the page that says the link no longer works.
 */
final readonly class OpenPayLink
{
    /** The query's field that carries the link's secret, as the server writes the link. */
    public const string SECRET_FIELD = 'link';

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
     * Exchange the link, and go on to the case's page.
     *
     * @param  Request  $request  The request, whose query holds the secret.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $secret = $request->query->all()[self::SECRET_FIELD] ?? null;
        $notWorking = new RedirectResponse($this->urls->route('payLink.notWorking', [], false), 303);
        if (! is_string($secret) || $secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return $notWorking;
        }
        $exchanged = $this->links->client(null)->exchangeSinglePurposeLink(new ExchangeSinglePurposeLinkRequest($secret));
        if ($exchanged instanceof Refusal) {
            return $this->outcome->refusedShown($request, $this->refusals->forPerson($exchanged, 'exchangeSinglePurposeLink'), null, $notWorking->getTargetUrl(), []);
        }
        if ($exchanged->type !== SinglePurposeLinkType::PayOverdue) {
            return $notWorking;
        }
        $this->tokens->keep($exchanged);

        return new RedirectResponse($this->urls->route('payLink.show', ['recoveryCaseId' => $exchanged->recordId], false), 303);
    }
}
