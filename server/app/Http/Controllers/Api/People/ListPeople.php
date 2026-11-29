<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\StudentReach;
use App\Enums\Catalogue\Permission;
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
use Psr\Clock\ClockInterface;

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
 * display name, ordered by it or by when each was made, and kept to those registered for a class of a
 * course or who have, or have not, completed one; any other filter is refused as for a caller who reaches
 * nobody; with `registeredForCourseId`, their students through that course. `registeredForCourseId` keeps
 * to the people registered for a class of its course.
 * `completedCourseId` and `notCompletedCourseId` keep to those who have, or have not, completed theirs, out
 * of everyone the list holds, for a caller who may view the holdings of every certification it grants, a
 * holding limited to the course counting. `hasComingRegistration` keeps to those who have, or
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
     * @param  PersonCourseFilters  $courses  The courses named, and who registered for or completed each.
     * @param  ClockInterface  $clock  The one moment the list judges standing at and its rows show it at.
     */
    public function __construct(
        private PersonListing $listing,
        private PersonViews $views,
        private PersonListSight $sight,
        private PermissionAnswer $permissions,
        private StudentReach $students,
        private PersonCourseFilters $courses,
        private ClockInterface $clock,
    ) {}

    /**
     * One page of the people.
     *
     * @param  ListPeopleRequest  $request  The search, the filters, the order and the page.
     * @return Page<Person>|Refusal A refusal with code `permissionMissing` for a filter or an order on a
     *                              field the caller may not see, `secondFactorNeeded` where only their
     *                              roles would let them see it and those powers are not live,
     *                              `unknownReference` naming the field of a course not on record, or
     *                              `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListPeopleRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $among = null;
        if ($this->permissions->holdsForEveryRecord($caller, Permission::MembersPersonView) !== true) {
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
        $courses = $this->courses->courses($request->courseIds());
        if ($courses instanceof Refusal) {
            return $courses;
        }
        // An instructor learns of a registration only through the course their student is theirs through.
        $registeredFor = $courses[PersonCourseFilters::REGISTERED_FOR];
        if ($among !== null && $registeredFor !== null) {
            $among = $this->students->studentsOf($caller, $registeredFor->id);
            if ($among instanceof Refusal) {
                return $among;
            }
        }
        $filter = $this->courses->keptTo($caller, $request->filter($among === null && $this->sight->searchesProfile($caller)), $courses, $among);
        if ($filter instanceof Refusal) {
            return $filter;
        }
        // A row shows where a person stands at the moment the list judged it, so a list by standing never shows another.
        $now = $this->clock->now();
        $page = $this->listing->page($filter, $request->page(), $now);
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(Person::of(...), $this->views->many($page->items, $caller, $now)));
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
