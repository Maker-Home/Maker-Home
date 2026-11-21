<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\StudentReach;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonSort;
use App\Http\Requests\People\ListPeopleRequest;
use App\Http\Resources\People\Person;
use App\Services\People\PersonCourseFilters;
use App\Services\People\PersonListing;
use App\Services\People\PersonListSight;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List and search the people on record (docs/design.md ADM-1, API-5, MEM-1, EVT-1): the roll, with words
 * to search for, filters and an order. A list names no record in its path, so it filters and sorts only on
 * fields whose visibility class the caller may see for everyone, as the permission function says; a
 * filter or an order on any other is refused, naming the permission that would show its field, and the
 * words are looked for in the address messages go to only where the caller may see it. Each person in
 * the answer carries the fields the caller may see for that person. A refusal is counted as a security
 * event, as a refusal for a missing permission always is (SEC-28), and the count stands although the
 * operation answers a refusal.
 *
 * A caller who may not see everyone's names but reaches people through the relationship `student`, an
 * instructor, is answered their students alone, as the permission function gives them: searched by the
 * display name, ordered by it or by when each was made, and kept to one course where `course` names it;
 * any other filter is refused as for a caller who reaches nobody. Where the course is named, a caller who
 * lists every person is answered the people its instructors would see. `courseCompleted` keeps to those
 * who have, or have not, completed it, for a caller who may view the holdings of every certification it
 * grants, a holding limited to the course counting. `hasComingRegistration` keeps to those who have, or
 * have not, a coming registration, as the registrations part says what one is, for a caller who may view
 * every event's registrations; an instructor reaching only their students is refused it as any other
 * filter beyond the name.
 */
final readonly class ListPeople
{
    /** The orders a list of students may take: by the name it shows, or by when each was made. */
    private const array STUDENT_SORTS = [PersonSort::DisplayName, PersonSort::DisplayNameDescending, PersonSort::CreatedAt, PersonSort::CreatedAtDescending];

    /**
     * @param  PersonListing  $listing  The roll.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  PersonListSight  $sight  Whether the caller may read the list as asked.
     * @param  PermissionAnswer  $permissions  Whether the caller sees everyone's names.
     * @param  StudentReach  $students  The caller's students, where they reach any.
     * @param  PersonCourseFilters  $courses  The course named, and who completed it.
     */
    public function __construct(
        private PersonListing $listing,
        private PersonViews $views,
        private PersonListSight $sight,
        private PermissionAnswer $permissions,
        private StudentReach $students,
        private PersonCourseFilters $courses,
    ) {}

    /**
     * One page of the people.
     *
     * @param  ListPeopleRequest  $request  The search, the filters, the order and the page.
     * @return Page<Person>|Refusal A refusal with code `permissionMissing` for a filter or an order on a
     *                              field the caller may not see, `secondFactorNeeded` where only their
     *                              roles would let them see it and those powers are not live,
     *                              `unknownReference` naming `course` for a course not on record,
     *                              `permissionMissing` for a course whose roster scope is `notCompleted`
     *                              named by a caller who lists everyone and may not see standing, or
     *                              `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListPeopleRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $among = null;
        if ($this->permissions->holdsForEveryRecord($caller, VisibilityClass::Name->seenWith()) !== true) {
            $among = $this->students->studentsOf($caller);
            if ($among instanceof Refusal) {
                return $among;
            }
        }
        // Whether the caller may read the list as asked is answered before what a filter names is looked for.
        $may = $among === null ? $this->sight->mayRead($caller, array_values($request->asked()), $request->permissionsAsked()) : $this->studentsMayBeRead($caller, $request);
        if ($may !== true) {
            return $may;
        }
        $course = $this->courses->course($request->courseId());
        if ($course instanceof Refusal) {
            return $course;
        }
        // A course whose instructors see the members not completed tells who is in good standing, so a caller who lists
        // everyone names it only where they may see standing; its instructors see those members by its setting.
        $standing = $among === null ? $this->courses->standingRefusal($caller, $course) : null;
        if ($standing !== null) {
            return $standing;
        }
        if ($among !== null && $course !== null) {
            $among = $this->students->studentsOf($caller, $course->id);
            if ($among instanceof Refusal) {
                return $among;
            }
        }
        $filter = $this->courses->keptTo($caller, $request->filter($among === null && $this->sight->searchesProfile($caller)), $course, $request->courseCompleted(), $among);
        if ($filter instanceof Refusal) {
            return $filter;
        }
        $page = $this->listing->page($filter, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(Person::of(...), $this->views->many($page->items, $caller)), $page->nextCursor);
    }

    /**
     * Whether a caller who reaches only their students may read the list as asked: searched by the name
     * and ordered by it or by when each was made, and nothing else, which is refused as for a caller who
     * reaches nobody, naming the permission that would show it.
     *
     * @param  Caller  $caller  The caller.
     * @param  ListPeopleRequest  $request  The request.
     */
    private function studentsMayBeRead(Caller $caller, ListPeopleRequest $request): true|Refusal
    {
        $asked = $request->asked();
        $sort = $request->validated('sort');
        unset($asked['sort']);
        $beyond = array_filter($asked, static fn (VisibilityClass $class): bool => $class !== VisibilityClass::Name);
        $sortBeyond = is_string($sort) && ! in_array(PersonSort::from($sort), self::STUDENT_SORTS, true);
        if ($beyond === [] && ! $sortBeyond && $request->permissionsAsked() === []) {
            return true;
        }

        return $this->sight->mayRead($caller, array_values($request->asked()), $request->permissionsAsked());
    }
}
