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

/**
 * What the Instructors card of an event's page draws (docs/design.md EVT-11, CERT-11): the people who
 * teach it, in the order the server answers them, and which of the card's controls the admin may use.
 * The controls are drawn only for an admin the API says may manage events, and never on a canceled event.
 * Add is drawn while fewer than eight are named: for a class, a choice among its course's instructors
 * (listCourseInstructors) who are not named on it yet; for an event with no course, the page that finds a
 * person, where the admin may search the roll. A name is a link where the admin may see people.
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
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
    ) {}

    /**
     * The card's facts. `offered` is empty where nothing is chosen from it.
     *
     * @param  CalendarEvent  $event  The event, as readManagedEvent answered it.
     * @return array{names: list<CalendarInstructor>, mayManage: bool, mayAdd: bool, mayFind: bool, offered: list<PersonSummary>, mayOpen: bool}
     */
    public function of(CalendarEvent $event): array
    {
        $names = $event->instructors ?? [];
        $mayManage = $event->cancellation === null && $this->access->holds(PermissionKey::EventsEventManage);
        $mayAdd = $mayManage && count($names) < self::MOST;

        return [
            'names' => $names,
            'mayManage' => $mayManage,
            'mayAdd' => $mayAdd,
            'mayFind' => $mayAdd && $event->course === null && $this->access->holds(PermissionKey::MembersPersonList),
            'offered' => $mayAdd && $event->course !== null ? $this->offered($event->course->id, $names) : [],
            'mayOpen' => $this->access->holds(PermissionKey::MembersPersonView),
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
