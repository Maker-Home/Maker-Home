<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\NoShowAppeals;

use App\ApiClient\ExchangeSinglePurposeLinkRequest;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /no-show-appeals/open?secret=…`: where the link in a no-show's notice lands (docs/design.md EVT-22,
 * SEC-32). The link's secret is exchanged at once, in the body of a call that carries no person's token, and
 * the browser is sent on to the appeal's page, whose address holds no secret; this address is never kept and
 * sends no referrer (App\Support\SecretFields). The token the exchange gives is kept in this browser's
 * session, apart from a signed-in person's. Opening the link appeals nothing: Send appeal is a press on that
 * page. A secret that does not work, a refusal that ends the link, or a link of another type, is answered at
 * this address with the page that says the link can't be used any more, which calls nothing. Any other refusal
 * of the exchange (a server that is down, too many requests) is drawn on the appeal's page in the server's
 * words, and the link may be opened again.
 */
final readonly class OpenNoShowAppealLink
{
    /** The query's field that carries the link's secret, as the server writes the link. */
    public const string SECRET_FIELD = 'secret';

    /** The longest secret passed on. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  LinkApi  $links  The API with no token, for the exchange.
     * @param  LinkTokens  $tokens  Where the token is kept.
     * @param  UrlGenerator  $urls  The pages it leads to.
     * @param  ShowNoShowAppealLinkNotWorking  $notWorking  The page that says it no longer works, drawn at this address.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private UrlGenerator $urls,
        private ShowNoShowAppealLinkNotWorking $notWorking,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * Exchange the link, and go on to the appeal's page.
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
        if ($exchanged instanceof Refusal && ! SendNoShowAppealLink::spent($exchanged)) {
            return new Response($this->views->make('public.noShowAppeals.show', [
                'sent' => false, 'readRefusal' => $this->refusals->forPerson($exchanged, 'exchangeSinglePurposeLink'),
            ])->render(), 200, ['Cache-Control' => 'no-store, private']);
        }
        if ($exchanged instanceof Refusal || $exchanged->type !== SinglePurposeLinkType::NoShowAppeal) {
            return ($this->notWorking)();
        }
        $this->tokens->keep($exchanged);

        return new RedirectResponse($this->urls->route('noShowAppealLinks.show', ['registrationId' => $exchanged->recordId], false), 303);
    }
}
