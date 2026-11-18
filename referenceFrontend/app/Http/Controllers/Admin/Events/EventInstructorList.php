<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\Refusal;
use App\ApiClient\SetEventInstructorsRequest;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Changes who teaches an event (docs/design.md EVT-11, setEventInstructors), for the Instructors card of
 * its page: it reads the event's instructors as they stand (readManagedEvent), changes the list as it is
 * asked, and sends it whole, in the order the server answered it. Each answer goes back to the event's
 * page, with the sentence for what was done or the refusal in the server's words at the card.
 */
final readonly class EventInstructorList
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Read the list, change it and send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The event's id.
     * @param  \Closure(list<string>): list<string>  $change  The list of people's ids as it is to be, from the list as it stands.
     * @param  string  $done  What was done, for the person.
     */
    public function change(Request $request, string $eventId, \Closure $change, string $done): RedirectResponse
    {
        $backTo = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        $managed = $this->api->readManagedEvent($eventId);
        if ($managed instanceof Refusal) {
            return $this->outcome->refused($request, $managed, 'readManagedEvent', EventInstructorCard::FORM, $backTo);
        }
        $now = array_map(static fn (CalendarInstructor $instructor): string => $instructor->id, $managed->event->instructors ?? []);
        $set = $this->api->setEventInstructors($eventId, new SetEventInstructorsRequest($change($now)));
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setEventInstructors', EventInstructorCard::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, $done);
    }
}
