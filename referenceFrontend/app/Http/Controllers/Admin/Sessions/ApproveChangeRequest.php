<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\ApproveSessionChangeRequestRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/{sessionId}/change-requests/{sessionChangeRequestId}/approval`: Approve, on a request's
 * page (`approveSessionChangeRequest`, docs/design.md EVT-11, EVT-25), with the form's idempotency key. The
 * move or the cancel is then made as any is. A double booking comes back as the session's own forms show
 * it, with Approve anyway, which sends the same with the double booking allowed. Either way the page is
 * drawn again: saying "Request approved" once, or with the refusal in the server's words. It goes with the
 * request's version tag as its page read it ({@see RecordTags}).
 */
final readonly class ApproveChangeRequest
{
    /** The form's name on the request's page. */
    public const string FORM = 'approveChangeRequest';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The request's page.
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
        $page = $this->urls->route('admin.sessions.changeRequests.show', ['sessionId' => $sessionId, 'sessionChangeRequestId' => $sessionChangeRequestId, ...ChangeProgram::listOf($request)]);
        $body = new ApproveSessionChangeRequestRequest(FormInput::text($request, SessionInput::DOUBLE_BOOKING) === '1' ? true : Omitted::Field);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'approveSessionChangeRequest', self::FORM, $page);
        }
        $approved = $this->api->approveSessionChangeRequest($sessionChangeRequestId, $body, $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($approved instanceof Refusal) {
            return $this->outcome->refused($request, $approved, 'approveSessionChangeRequest', self::FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowChangeRequest::WHOLE);
    }
}
