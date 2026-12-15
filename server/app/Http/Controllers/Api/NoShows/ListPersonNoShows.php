<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\NoShows\PersonNoShow;
use App\Models\People\Person;
use App\Services\NoShows\PersonNoShowsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's history of no-shows (docs/design.md EVT-21), for the admin who decides their blocks:
 * every no-show they have, one that no longer counts among them, the newest session first, each with its
 * session and its day, its place on the ladder now, its excuse and the block it called for. A person the
 * caller may not read is refused exactly as an id that names nobody is refused them (SEC-10, R129).
 */
final readonly class ListPersonNoShows
{
    /**
     * @param  PersonNoShowsInclude  $noShows  Reads a page, as the include of the person's read does.
     */
    public function __construct(private PersonNoShowsInclude $noShows) {}

    /**
     * One page of the person's no-shows.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<PersonNoShow>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->noShows->page($personId, $request->page());
    }
}
