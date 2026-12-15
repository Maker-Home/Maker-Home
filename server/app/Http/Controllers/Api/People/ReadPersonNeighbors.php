<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\ReadPersonNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\People\Person;
use App\Services\People\PersonListing;
use App\Services\People\PersonListVisibility;
use App\Services\People\PersonProgramFilters;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read where a person stands in a list of people (docs/design.md ADM-1, R526): the people before and after
 * them under the list's own words, filters and order, their place and the total, so that a person's page
 * can step through the list it was opened from. The list is worked out afresh and nothing is kept. It is
 * read as the list is, by a caller who may list people, and a filter or an order on a field
 * the caller may not see is refused as the list refuses it. A person who is no longer in the list keeps
 * their place by their own name or moment made. A list kept to one standing answers a place and a total as
 * any list does. A caller who may not read the person the path names is answered not
 * found, as for an id that names nobody (R129). `hasComingRegistration` asks, as the list asks it, the
 * permission to view every session's registrations.
 */
final readonly class ReadPersonNeighbors
{
    /**
     * @param  PersonListing  $listing  The roll.
     * @param  PersonListVisibility  $visibility  Whether the caller may read the list as asked.
     * @param  PersonProgramFilters  $programs  The programs named, and who registered for or completed each.
     */
    public function __construct(
        private PersonListing $listing,
        private PersonListVisibility $visibility,
        private PersonProgramFilters $programs,
    ) {}

    /**
     * The person's place.
     *
     * @param  ReadPersonNeighborsRequest  $request  The list's words, filters and order.
     * @param  Person  $personId  The person the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a filter or an order on a
     *                               field the caller may not see, or `secondFactorNeeded` where only
     *                               their roles would let them see it and those powers are not live,; a program not on record keeps nobody.
     */
    public function __invoke(ReadPersonNeighborsRequest $request, Person $personId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        $may = $this->visibility->mayRead($caller, array_values($request->asked()), $request->permissionsAsked());
        if ($may !== true) {
            return $may;
        }
        $programs = $this->programs->programs($request->programIds());
        $filter = $this->programs->keptTo($caller, $request->filter($this->visibility->searchesProfile($caller)), $programs, null, $this->programs->namesNone($request->programIds(), $programs));
        if ($filter instanceof Refusal) {
            return $filter;
        }
        $neighbors = $this->listing->neighbors($filter, $personId);

        return ListNeighbors::of($neighbors->map(static fn (Person $person): ListNeighbor => new ListNeighbor($person->publicId(), $person->display_name)));
    }
}
