<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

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
 * `DELETE /admin/classDemand/requests/{classRequestId}`: Close, from the confirm box of a row of the
 * people interested in a course or of the Suggestions tab (`withdrawClassRequest`, docs/design.md EVT-17),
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
     * @param  string  $classRequestId  The request.
     */
    public static function form(string $classRequestId): string
    {
        return 'closeRequest-'.$classRequestId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $classRequestId  The request.
     */
    public function __invoke(Request $request, string $classRequestId): RedirectResponse
    {
        $backTo = ClassDemandTabs::asPressedOn($request, $this->urls->route(FormInput::text($request, 'from') === 'suggestions' ? ShowClassRequests::SUGGESTIONS : 'admin.classDemand.requests'));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawClassRequest', self::form($classRequestId), $backTo);
        }
        $reason = FormInput::text($request, 'reason');
        $closed = $reason === ''
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Give the reason.', 'The frontend did not send the form: the reason is empty.', ['reason' => 'Give the reason.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->withdrawClassRequest($classRequestId, $etag, $reason);
        if ($closed instanceof Refusal) {
            return $this->outcome->refused($request, $closed, 'withdrawClassRequest', self::form($classRequestId), $backTo);
        }

        return $this->outcome->shown($request, $backTo, 'classRequests');
    }
}
