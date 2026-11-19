<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\ListPeopleRequest;
use App\Http\Resources\People\Person;
use App\Services\People\PersonListing;
use App\Services\People\PersonListSight;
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
 * the answer carries the fields the caller may see for that person. A refusal is counted as a security
 * event, as a refusal for a missing permission always is (SEC-28), and the count stands although the
 * operation answers a refusal.
 */
final readonly class ListPeople
{
    /**
     * @param  PersonListing  $listing  The roll.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  PersonListSight  $sight  Whether the caller may read the list as asked.
     */
    public function __construct(
        private PersonListing $listing,
        private PersonViews $views,
        private PersonListSight $sight,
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
        $may = $this->sight->mayRead($caller, array_values($request->asked()), $request->permissionsAsked());
        if ($may !== true) {
            return $may;
        }
        $page = $this->listing->page($request->filter($this->sight->searchesProfile($caller)), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(Person::of(...), $this->views->many($page->items, $caller)), $page->nextCursor);
    }
}
