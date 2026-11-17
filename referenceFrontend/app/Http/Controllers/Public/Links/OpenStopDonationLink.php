<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

use App\ApiClient\ExchangeSinglePurposeLinkRequest;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /donate/stop?secret=…`: where the link in a monthly donation's receipt lands (docs/design.md PAY-18,
 * SEC-32), opened as a pay link is ({@see OpenPayLink}). The link's secret is exchanged at once, in the
 * body of a call that carries no person's token, and the browser is sent on to the donation's page, whose
 * address holds no secret; this address is never kept and sends no referrer (App\Support\SecretFields).
 * The token the exchange gives is kept in this browser's session, apart from a signed-in person's, and
 * the donation's page calls with it. Opening the link does nothing more: stopping is a press on that
 * page. A secret that does not work, or a link that is not one to stop a donation, leads to the page
 * that says the link no longer works.
 */
final readonly class OpenStopDonationLink
{
    /** The query's field that carries the link's secret, as the server writes the link. */
    public const string SECRET_FIELD = 'secret';

    /** The longest secret passed on. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  LinkApi  $links  The API with no token, for the exchange.
     * @param  LinkTokens  $tokens  Where the token is kept.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The refusal for the page that says the link does not work.
     * @param  UrlGenerator  $urls  The pages it leads to.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Exchange the link, and go on to the donation's page.
     *
     * @param  Request  $request  The request, whose query holds the secret.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $secret = $request->query->all()[self::SECRET_FIELD] ?? null;
        $notWorking = new RedirectResponse($this->urls->route('donate.stop.notWorking', [], false), 303);
        if (! is_string($secret) || $secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return $notWorking;
        }
        $exchanged = $this->links->client(null)->exchangeSinglePurposeLink(new ExchangeSinglePurposeLinkRequest($secret));
        if ($exchanged instanceof Refusal) {
            $this->feedback->refused($this->refusals->forPerson($exchanged, 'exchangeSinglePurposeLink'));

            return $notWorking;
        }
        if ($exchanged->type !== SinglePurposeLinkType::StopDonation) {
            return $notWorking;
        }
        $this->tokens->keep($exchanged);

        return new RedirectResponse($this->urls->route('donate.stop.show', ['recurringItemId' => $exchanged->recordId], false), 303);
    }
}
