<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/events/{eventId}/meetings`: give an event its meetings and its place, or move a published
 * one with its reason (setEventMeetings, docs/design.md EVT-15, EVT-8, EVT-25). Each time typed is read
 * where the organization is and sent as a moment in UTC ({@see EventInput}); a time the clocks skip is
 * refused on its field before anything is sent. An area another event holds then is refused by the
 * server in words that name that event and its time, which the form then shows. It goes with the event's
 * version tag the form was drawn with ({@see RecordTags}). For an event of a run, the form's choice says
 * which of its events take them (EVT-15), sent as `range`: each other event gets the same times moved by
 * its own distance in days, and the same place.
 */
final readonly class SetEventMeetings
{
    /** The form's name on its page. */
    public const string FORM = 'eventMeetings';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the times typed.
     * @param  UrlGenerator  $urls  The event's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $form = $this->urls->route('admin.events.meetings', ['eventId' => $eventId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setEventMeetings', self::FORM, $form);
        }
        $meetings = (new EventInput($request, $this->time))->toMeetings();
        $set = $meetings instanceof Refusal ? $meetings : $this->api->setEventMeetings($eventId, $meetings, $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setEventMeetings', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.events.show', ['eventId' => $eventId]), 'The times and the location were saved.');
    }
}
