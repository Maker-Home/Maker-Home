<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\Refusal;
use App\ApiClient\SetEventInstructorsRequest;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Changes who teaches an event (docs/design.md EVT-11, setEventInstructors), for the Instructors card of
 * its page: it reads the event's instructors as they stand (readEvent), changes the list as it is
 * asked, and sends it whole, in the order the server answered it. Each answer goes back to the event's
 * page, with the sentence for what was done or the refusal in the server's words at the card. It goes with
 * the event's version tag the form was drawn with ({@see RecordTags}), not the read's, so a list changed
 * since the page was drawn is refused and not changed unseen. For an event of a run, the list is set on this
 * event, this and following events, or all events of the run, as the form's choice sent it (EVT-15): this
 * event's list, changed, replaces each one's.
 */
final readonly class EventInstructorList
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     * @param  OrganizationTime  $time  What the form's reader of its choices takes.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private OrganizationTime $time,
    ) {}

    /**
     * Read the list, change it and send it.
     *
     * @param  Request  $request  The form's request, with the tag it was drawn with.
     * @param  string  $eventId  The event's id.
     * @param  \Closure(list<string>): list<string>  $change  The list of people's ids as it is to be, from the list as it stands.
     * @param  string  $parts  The parts the press redraws, the event's instructors among them.
     * @param  ?string  $refusedTo  The form's own page, where a refusal is drawn beside the form that sent it; null for the event's page.
     */
    public function change(Request $request, string $eventId, \Closure $change, string $parts, ?string $refusedTo = null): RedirectResponse
    {
        $page = $this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)]);
        $backTo = $refusedTo ?? $page;
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setEventInstructors', EventInstructorCard::FORM, $backTo);
        }
        $range = (new EventInput($request, $this->time))->range();
        if ($range instanceof Refusal) {
            return $this->outcome->refused($request, $range, 'setEventInstructors', EventInstructorCard::FORM, $backTo);
        }
        $managed = $this->pool->readEvent($eventId)->answer();
        if ($managed instanceof Refusal) {
            return $this->outcome->refused($request, $managed, 'readEvent', EventInstructorCard::FORM, $backTo);
        }
        $now = array_map(static fn (CalendarInstructor $instructor): string => $instructor->id, $managed->instructors ?? []);
        $set = $this->api->setEventInstructors($eventId, new SetEventInstructorsRequest($change($now), $range), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setEventInstructors', EventInstructorCard::FORM, $backTo);
        }

        return $this->outcome->shown($request, $page, $parts);
    }
}
