<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/demand/requests/{sessionRequestId}`: Close, from the confirm box of a row of the
 * people interested in a program or of the Suggestions tab (`withdrawSessionRequest`, docs/design.md EVT-17),
 * with the reason its person is told. The page it was sent from (`from`) then says "Request closed" once; a refusal is shown
 * at the top of that tab in the server's words. It goes with the version tag of the request's row as the list
 * drew it ({@see RecordTags}).
 */
final readonly class CloseRequest
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The tab it was sent from.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The name of a row's form, as its refusal names it.
     *
     * @param  string  $sessionRequestId  The request.
     */
    public static function form(string $sessionRequestId): string
    {
        return 'closeRequest-'.$sessionRequestId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $sessionRequestId  The request.
     */
    public function __invoke(Request $request, string $sessionRequestId): RedirectResponse
    {
        $backTo = DemandTabs::asPressedOn($request, $this->urls->route(FormInput::text($request, 'from') === 'suggestions' ? ShowSessionRequests::SUGGESTIONS : 'admin.demand.requests'));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawSessionRequest', self::form($sessionRequestId), $backTo);
        }
        $reason = FormInput::text($request, 'reason');
        $closed = $reason === ''
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Give the reason.', 'The frontend did not send the form: the reason is empty.', ['reason' => 'Give the reason.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->withdrawSessionRequest($sessionRequestId, $etag, $reason);
        if ($closed instanceof Refusal) {
            return $this->outcome->refused($request, $closed, 'withdrawSessionRequest', self::form($sessionRequestId), $backTo);
        }

        return $this->outcome->shown($request, $backTo, 'sessionRequests');
    }
}
