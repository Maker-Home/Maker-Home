<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\DeclineEventChangeRequestRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/changeRequests/{eventChangeRequestId}/decline`: Decline, from its form
 * ({@see ShowDeclineChangeRequest}) (`declineEventChangeRequest`, docs/design.md EVT-11), with the reason
 * the instructor is told and the form's idempotency key. The request's page then says "Request declined"
 * once; a refusal goes back to the form in the server's words, what was typed kept. It goes with the
 * request's version tag as its form read it ({@see RecordTags}).
 */
final readonly class DeclineChangeRequest
{
    /** The form's name on its page. */
    public const string FORM = 'declineChangeRequest';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The request's page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The class.
     * @param  string  $eventChangeRequestId  The request.
     */
    public function __invoke(Request $request, string $eventId, string $eventChangeRequestId): RedirectResponse
    {
        $at = ['eventId' => $eventId, 'eventChangeRequestId' => $eventChangeRequestId, ...ChangeCourse::listOf($request)];
        $form = $this->urls->route('admin.events.changeRequests.decline', $at);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'declineEventChangeRequest', self::FORM, $form);
        }
        $reason = FormInput::text($request, 'reason');
        $declined = $reason === ''
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some fields aren\'t valid. Check them and try again.', 'The frontend did not send the form: the reason is empty.', ['reason' => 'Give the reason.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->declineEventChangeRequest($eventChangeRequestId, new DeclineEventChangeRequestRequest($reason), $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($declined instanceof Refusal) {
            return $this->outcome->refused($request, $declined, 'declineEventChangeRequest', self::FORM, $form);
        }

        return $this->outcome->shown($request, $this->urls->route('admin.events.changeRequests.show', $at), ShowChangeRequest::WHOLE);
    }
}
