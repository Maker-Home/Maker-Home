<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\CourseInstructor;
use App\ApiClient\PersonReference;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What the Instructors card of an event's page draws (docs/design.md EVT-11, CERT-11): the people who
 * teach it, in the order the server answers them, and which of the card's controls the admin may use.
 * The controls are never drawn on a canceled event (`open`), and the page draws each disabled for an admin
 * who may not call `setEventInstructors`. Add instructor stands in the card's head while fewer than eight
 * are named (`room`), and opens its form in a modal: for a class, a choice among its course's instructors
 * who are not named on it yet ({@see offered()}, read by the form alone); for an event with no course,
 * the page that finds a person. A name is a link to the person's page where the admin may call `readPerson` (`links`), and
 * plain words otherwise.
 */
final readonly class EventInstructorCard
{
    /** The form's name on the event's page, as its refusal names it. */
    public const string FORM = 'instructors';

    /** The most people an event names as its instructors. */
    public const int MOST = 8;

    /** How many of a course's instructors the choice reads: the API's largest page. */
    private const int PAGE = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the admin may do.
     * @param  UrlGenerator  $urls  Each instructor's page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * The card's facts.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @return array{names: list<CalendarInstructor>, open: bool, room: bool, links: array<string, string>}
     */
    public function of(CalendarEvent $event): array
    {
        $names = $event->instructors ?? [];
        $open = $event->cancellation === null;
        $room = $open && count($names) < self::MOST;
        $links = [];
        foreach ($names as $instructor) {
            if ($this->access->mayOpenPerson($instructor->id)) {
                $links[$instructor->id] = $this->urls->route('admin.people.show', ['personId' => $instructor->id]);
            }
        }

        return [
            'names' => $names,
            'open' => $open,
            'room' => $room,
            'links' => $links,
        ];
    }

    /**
     * What the form that adds an instructor to a class offers ({@see ShowChooseEventInstructor}): the
     * course's instructors who are not named on the class yet; none where the class has no room, the
     * person may not set its instructors or list its course's, or the list is refused.
     *
     * @param  CalendarEvent  $event  The class, as readEvent answered it.
     * @return list<PersonReference>
     */
    public function offered(CalendarEvent $event): array
    {
        $names = $event->instructors ?? [];
        if ($event->course === null || $event->cancellation !== null || count($names) >= self::MOST
            || ! $this->access->mayCall('setEventInstructors') || ! $this->access->mayCall('listCourseInstructors')) {
            return [];
        }
        $courseId = $event->course->id;
        $listed = $this->api->listCourseInstructors($courseId, null, self::PAGE);
        if ($listed instanceof Refusal) {
            return [];
        }
        $named = array_map(static fn (CalendarInstructor $instructor): string => $instructor->id, $names);

        $people = array_map(static fn (CourseInstructor $row): PersonReference => $row->person, $listed->items);

        return array_values(array_filter($people, static fn (PersonReference $person): bool => ! in_array($person->id, $named, true)));
    }
}
