<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\ReadPersonNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\People\Person;
use App\Services\People\PersonCourseFilters;
use App\Services\People\PersonListing;
use App\Services\People\PersonListSight;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read where a person stands in a list of people (docs/design.md ADM-1, R526): the people before and after
 * them under the list's own words, filters and order, their place and the total, so that a person's page
 * can step through the list it was opened from. The list is worked out afresh and nothing is kept. It is
 * read as the list is, by a caller who may see the names of everyone, and a filter or an order on a field
 * the caller may not see is refused as the list refuses it. A person who is no longer in the list keeps
 * their place by their own name or moment made. A list kept to one standing answers the people on either
 * side and no place and no total. A caller who may not name the person the path names is answered not
 * found, as for an id that names nobody (R129). `hasComingRegistration` asks, as the list asks it, the
 * permission to view every event's registrations.
 */
final readonly class ReadPersonNeighbors
{
    /**
     * @param  PersonListing  $listing  The roll.
     * @param  PersonListSight  $sight  Whether the caller may read the list as asked.
     * @param  PersonCourseFilters  $courses  The course named, and who completed it.
     */
    public function __construct(
        private PersonListing $listing,
        private PersonListSight $sight,
        private PersonCourseFilters $courses,
    ) {}

    /**
     * The person's place.
     *
     * @param  ReadPersonNeighborsRequest  $request  The list's words, filters and order.
     * @param  Person  $personId  The person the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a filter or an order on a
     *                               field the caller may not see, or `secondFactorNeeded` where only
     *                               their roles would let them see it and those powers are not live, or
     *                               `unknownReference` naming `course` for a course not on record.
     */
    public function __invoke(ReadPersonNeighborsRequest $request, Person $personId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        $may = $this->sight->mayRead($caller, array_values($request->asked()), $request->permissionsAsked());
        if ($may !== true) {
            return $may;
        }
        $course = $this->courses->course($request->courseId());
        if ($course instanceof Refusal) {
            return $course;
        }
        $standing = $this->courses->standingRefusal($caller, $course);
        if ($standing !== null) {
            return $standing;
        }
        $filter = $this->courses->keptTo($caller, $request->filter($this->sight->searchesProfile($caller)), $course, $request->courseCompleted(), null);
        if ($filter instanceof Refusal) {
            return $filter;
        }
        $neighbors = $this->listing->neighbors($filter, $personId);

        return ListNeighbors::of($neighbors->map(static fn (Person $person): ListNeighbor => new ListNeighbor($person->publicId(), $person->display_name)));
    }
}
