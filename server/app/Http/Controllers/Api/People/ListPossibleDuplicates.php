<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Services\People\PersonListing;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\People\PossibleDuplicate;
use App\Support\Refusal;

/**
 * List the people a person looks like (docs/design.md MEM-14): people already on record who share their
 * name and date of birth, an email address, a phone number or a postal address, for an admin to review
 * and merge. It decides nothing. A person the caller may not read is in no page and no count, and a
 * caller who may not read the person the path names is refused, as for an id that names nobody (R129). It is read only by a caller who lists every person: an instructor, who reaches their
 * students through the relationship `student`, is refused it as the list of every person refuses them. An admin asks for it when adding a person or merging two records, and not each time a
 * person's page opens.
 */
final readonly class ListPossibleDuplicates
{
    /**
     * @param  PersonListing  $listing  Pages the candidates.
     * @param  PersonViews  $views  Whom the caller reaches, as the list of people does.
     * @param  PermissionAnswer  $permissions  Whether the caller lists every person.
     */
    public function __construct(
        private PersonListing $listing,
        private PersonViews $views,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the candidates, of those whom the caller may read.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<Reference>|Refusal A refusal with code `malformed` for a cursor this list did not give,
     *                                 or `permissionMissing` or `secondFactorNeeded` for a caller who
     *                                 does not list every person.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $caller = Caller::of($request);
        $everyone = $this->permissions->holdsForEveryRecord($caller, Permission::MembersPersonListView);
        if ($everyone !== true) {
            return $everyone;
        }
        $candidates = $this->listing->duplicates($personId, $request->page(), fn (array $people): array => $this->views->reachable($people, $caller));
        if ($candidates instanceof Refusal) {
            return $candidates;
        }

        return $candidates->withItems(array_map(static fn (PossibleDuplicate $duplicate): Reference => Reference::of($duplicate->person), $candidates->items));
    }
}
