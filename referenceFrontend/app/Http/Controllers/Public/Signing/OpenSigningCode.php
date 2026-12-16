<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use App\ApiClient\Refusal;
use App\ApiClient\SignatureRequestStatus;
use App\Services\Links\LinkApi;
use App\Support\Ids;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /sign?request=…&secret=…`: where the code to sign on an instructor's card lands, scanned with the
 * person's own phone (docs/design.md AGR-6, SEC-18, SEC-19). It reads the request with the code's secret, in a
 * call that carries no person's token. A request open, or signed already, is kept in this browser's session
 * ({@see SigningCodes}) and the browser goes on to its page, whose address carries nothing of the code; any
 * other, or a code that is wrong, is answered at this address with the page that says it no longer works. This
 * address is never kept and sends no referrer (App\Support\SecretFields).
 */
final readonly class OpenSigningCode
{
    /** The query's field that carries the request's id. */
    public const string REQUEST_FIELD = 'request';

    /** The query's field that carries the code's secret. */
    public const string SECRET_FIELD = 'secret';

    /** The longest secret passed on. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  LinkApi  $links  The API with no token.
     * @param  SigningCodes  $codes  Where the code is kept.
     * @param  UrlGenerator  $urls  The pages it leads to.
     * @param  ShowSigningNotWorking  $notWorking  The page that says it no longer works, drawn at this address.
     */
    public function __construct(
        private LinkApi $links,
        private SigningCodes $codes,
        private UrlGenerator $urls,
        private ShowSigningNotWorking $notWorking,
    ) {}

    /**
     * Read the request, and go on to its page.
     *
     * @param  Request  $request  The request, whose query holds the request's id and the code's secret.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $query = $request->query->all();
        $signatureRequestId = $query[self::REQUEST_FIELD] ?? null;
        $secret = $query[self::SECRET_FIELD] ?? null;
        if (! is_string($signatureRequestId) || preg_match(Ids::REGEX, $signatureRequestId) !== 1 || ! is_string($secret) || $secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return ($this->notWorking)();
        }
        $read = $this->links->client(null)->readSignatureRequest($signatureRequestId, $secret);
        if ($read instanceof Refusal || ! in_array($read->status, [SignatureRequestStatus::Open, SignatureRequestStatus::Signed], true)) {
            return ($this->notWorking)();
        }
        $this->codes->keep($read->id, $secret, $read->expiresAt);

        return new RedirectResponse($this->urls->route('signing.show', ['signatureRequestId' => $read->id], false), 303);
    }
}
