<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\People\Affiliation;
use App\Models\People\Person;
use App\Services\People\PersonAffiliationsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's affiliations for a lower price (docs/design.md MEM-23): an admin's page of a person shows them,
 * and the person's own profile, each going on from the first page that the person's read gives in its
 * include `affiliations`. Ended ones are listed too, the newest first. Who recorded and ended each, and why, are
 * given only to a caller who reads people's affiliations. A person the caller may not see is refused, exactly as
 * an id that names nobody is (R129).
 */
final readonly class ListPersonAffiliations
{
    /**
     * @param  PersonAffiliationsInclude  $affiliations  Builds the page, as the include does.
     */
    public function __construct(private PersonAffiliationsInclude $affiliations) {}

    /**
     * One page of the person's affiliations.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<Affiliation>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->affiliations->page($personId, $request->page());
    }
}
