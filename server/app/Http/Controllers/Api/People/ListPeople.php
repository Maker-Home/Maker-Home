<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\People\ListPeopleRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonListing;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List and search the people on record (docs/design.md ADM-1, API-5, MEM-1): the roll, with words to
 * search for, filters and an order. A list names no record in its path, so it filters and sorts only on
 * fields whose visibility class the caller may see for everyone, as the permission function says; a
 * filter or an order on any other is refused, naming the permission that would show its field, and the
 * words are looked for in the address messages go to only where the caller may see it. Each person in
 * the answer carries the fields the caller may see for that person.
 */
final readonly class ListPeople
{
    /**
     * @param  PersonListing  $listing  The roll.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  PermissionAnswer  $permissions  Which fields the caller may see for everyone.
     */
    public function __construct(
        private PersonListing $listing,
        private PersonViews $views,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the people.
     *
     * @param  ListPeopleRequest  $request  The search, the filters, the order and the page.
     * @return Page<Person>|Refusal A refusal with code `permissionMissing` for a filter or an order on a
     *                              field the caller may not see, `secondFactorNeeded` where only their
     *                              roles would let them see it and those powers are not live, or
     *                              `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListPeopleRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        foreach ([VisibilityClass::Name, ...array_values($request->asked())] as $class) {
            $everyone = $this->permissions->holdsForEveryRecord($caller, $class->seenWith());
            if ($everyone !== true) {
                return $everyone;
            }
        }
        $searchesEmail = $this->permissions->holdsForEveryRecord($caller, VisibilityClass::Profile->seenWith()) === true;
        $page = $this->listing->page($request->filter($searchesEmail), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (PersonRecord $person): Person => Person::of($this->views->of($person, $caller)), $page->items), $page->nextCursor);
    }
}
