<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelEventRequest;
use App\ApiClient\EventRange;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/cancellation`: cancel an event, with the reason people will read
 * (cancelEvent, docs/design.md EVT-8; decision 17 of the events plan). It frees its area; a published
 * one stays on the calendar, marked canceled with the reason, until it is over. The box carries an
 * idempotency key, so a second press cancels once. It goes with the event's version tag the box was drawn
 * with ({@see RecordTags}), so an event changed since it was shown is not canceled unseen. For an event
 * of a run, the box's choice says which of its events are canceled (EVT-15): this event, this and
 * following events, or all events of the run, sent as `range`; an event of no run sends none.
 */
final readonly class CancelEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Handed to the form's reader.
     * @param  UrlGenerator  $urls  The event's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The box's form, with the reason.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelEvent', ShowEvent::CANCEL_FORM, $page);
        }
        $range = (new EventInput($request, $this->time))->range();
        $canceled = $range instanceof Refusal ? $range : $this->api->cancelEvent($eventId, new CancelEventRequest(FormInput::text($request, 'reason'), $range), $etag, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelEvent', ShowEvent::CANCEL_FORM, $page);
        }

        return $this->outcome->done($request, $page, $range === EventRange::ThisAndFollowing || $range === EventRange::AllEvents ? 'The events were canceled.' : 'The event was canceled.');
    }
}
