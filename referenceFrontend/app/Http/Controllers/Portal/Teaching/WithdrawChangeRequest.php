<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/teaching/{sessionId}/change-requests/{sessionChangeRequestId}`: Withdraw, in the notice of a
 * request still waiting on the class's card (`withdrawSessionChangeRequest`, docs/design.md EVT-11), behind
 * the kit's "are you sure". The card comes back and says "Request withdrawn" once; a refusal is shown at
 * its top, in the server's words. It goes with the request's version tag as the card drew it ({@see
 * RecordTags}), empty where the card could not read the class's requests.
 */
final readonly class WithdrawChangeRequest
{
    /** The form's name on the card. */
    public const string FORM = 'withdrawChangeRequest';

    /** What the card says once the request is withdrawn. */
    public const string WITHDRAWN = 'Request withdrawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The class's card.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The class.
     * @param  string  $sessionChangeRequestId  The request.
     */
    public function __invoke(Request $request, string $sessionId, string $sessionChangeRequestId): RedirectResponse
    {
        $card = $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawSessionChangeRequest', self::FORM, $card);
        }
        $withdrawn = $this->api->withdrawSessionChangeRequest($sessionChangeRequestId, $etag);
        if ($withdrawn instanceof Refusal) {
            return $this->outcome->refused($request, $withdrawn, 'withdrawSessionChangeRequest', self::FORM, $card);
        }

        return $this->outcome->done($request, $card, self::WITHDRAWN);
    }
}
