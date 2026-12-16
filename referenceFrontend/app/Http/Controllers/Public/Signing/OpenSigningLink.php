<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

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
 * `GET /sign/open?secret=…`: where the emailed link to sign lands (docs/design.md AGR-6,
 * SEC-32). The link's secret is exchanged at once, in the body of a call that carries no person's token,
 * and the token it gives is kept in this browser's session ({@see LinkTokens}), apart from a signed-in
 * person's; the browser goes on to the request's page, whose address holds no secret. This address is
 * never kept and sends no referrer (App\Support\SecretFields). A secret that does not work, or a link of
 * another type, is answered at this address with the page that says it no longer works.
 */
final readonly class OpenSigningLink
{
    /** The query's field that carries the link's secret, as the server writes the link. */
    public const string SECRET_FIELD = 'secret';

    /** The longest secret passed on. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  LinkApi  $links  The API with no token, for the exchange.
     * @param  LinkTokens  $tokens  Where the token is kept.
     * @param  UrlGenerator  $urls  The pages it leads to.
     * @param  ShowSigningNotWorking  $notWorking  The page that says it no longer works, drawn at this address.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private UrlGenerator $urls,
        private ShowSigningNotWorking $notWorking,
    ) {}

    /**
     * Exchange the link, and go on to its request's page.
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
        if ($exchanged instanceof Refusal || $exchanged->type !== SinglePurposeLinkType::SignatureRequest) {
            return ($this->notWorking)();
        }
        $this->tokens->keep($exchanged);

        return new RedirectResponse($this->urls->route('signing.show', ['signatureRequestId' => $exchanged->recordId], false), 303);
    }
}
