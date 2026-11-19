<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\CourseInstructor;
use App\ApiClient\PermissionKey;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What the Instructors card of an event's page draws (docs/design.md EVT-11, CERT-11): the people who
 * teach it, in the order the server answers them, and which of the card's controls the admin may use.
 * The controls are never drawn on a canceled event (`open`), and are drawn disabled for an admin the API
 * says may not manage events (`mayManage`). Add is drawn while fewer than eight are named (`room`): for a
 * class, a choice among its course's instructors (listCourseInstructors) who are not named on it yet,
 * read only for an admin who may manage events; for an event with no course, the page that finds a
 * person, which also needs searching the roll (`mayFind`). A name is a link to the person's page where
 * the admin may see people (`links`), and plain words otherwise.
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
     * The card's facts. `offered` is empty where nothing is chosen from it.
     *
     * @param  CalendarEvent  $event  The event, as readManagedEvent answered it.
     * @return array{names: list<CalendarInstructor>, open: bool, room: bool, mayManage: bool, mayFind: bool, offered: list<PersonSummary>, links: array<string, string>}
     */
    public function of(CalendarEvent $event): array
    {
        $names = $event->instructors ?? [];
        $open = $event->cancellation === null;
        $room = $open && count($names) < self::MOST;
        $links = [];
        if ($this->access->holds(PermissionKey::MembersPersonView)) {
            foreach ($names as $instructor) {
                $links[$instructor->id] = $this->urls->route('admin.people.show', ['personId' => $instructor->id]);
            }
        }

        return [
            'names' => $names,
            'open' => $open,
            'room' => $room,
            'mayManage' => $this->access->holds(PermissionKey::EventsEventManage),
            'mayFind' => $this->access->holds(PermissionKey::EventsEventManage) && $this->access->holds(PermissionKey::MembersPersonList),
            'offered' => $room && $this->access->holds(PermissionKey::EventsEventManage) && $event->course !== null ? $this->offered($event->course->id, $names) : [],
            'links' => $links,
        ];
    }

    /**
     * The course's instructors who are not named on the class yet; none where the list is refused.
     *
     * @param  string  $courseId  The class's course.
     * @param  list<CalendarInstructor>  $names  Who the class names now.
     * @return list<PersonSummary>
     */
    private function offered(string $courseId, array $names): array
    {
        $listed = $this->api->listCourseInstructors($courseId, null, self::PAGE);
        if ($listed instanceof Refusal) {
            return [];
        }
        $named = array_map(static fn (CalendarInstructor $instructor): string => $instructor->id, $names);

        $people = array_map(static fn (CourseInstructor $row): PersonSummary => $row->person, $listed->items);

        return array_values(array_filter($people, static fn (PersonSummary $person): bool => ! in_array($person->id, $named, true)));
    }
}
