<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\ApproveEventChangeRequestRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/changeRequests/{eventChangeRequestId}/approval`: Approve, on a request's
 * page (`approveEventChangeRequest`, docs/design.md EVT-11, EVT-25), with the form's idempotency key. The
 * move or the cancel is then made as any is. A double booking comes back as the event's own forms show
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
     * @param  string  $eventId  The class.
     * @param  string  $eventChangeRequestId  The request.
     */
    public function __invoke(Request $request, string $eventId, string $eventChangeRequestId): RedirectResponse
    {
        $page = $this->urls->route('admin.events.changeRequests.show', ['eventId' => $eventId, 'eventChangeRequestId' => $eventChangeRequestId, ...ChangeCourse::listOf($request)]);
        $body = new ApproveEventChangeRequestRequest(FormInput::text($request, EventInput::DOUBLE_BOOKING) === '1' ? true : Omitted::Field);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'approveEventChangeRequest', self::FORM, $page);
        }
        $approved = $this->api->approveEventChangeRequest($eventChangeRequestId, $body, $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($approved instanceof Refusal) {
            return $this->outcome->refused($request, $approved, 'approveEventChangeRequest', self::FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowChangeRequest::WHOLE);
    }
}
