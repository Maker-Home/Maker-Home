<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ItemWaitlists;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\ItemWaitlists\ItemWaitlistEntryList;
use App\Models\People\Person;
use App\Services\Items\ItemWaitlistReader;
use App\Services\Items\ItemWaitlistResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a person's entries on the waitlists of extra items (docs/design.md SVC-10, POR-6), newest first,
 * ended ones included: the portal's Items page calls it to show where the member is in line and the
 * offer they hold. A member reads their own, the person who pays for them theirs, and a household's adult
 * those of its people; who else may is the permission function's (PRM-15). A person the caller may not be
 * given is answered not found, as an id that names nobody (R129).
 */
final readonly class ListPersonItemWaitlistEntries
{
    /**
     * @param  ItemWaitlistReader  $reader  The entries.
     * @param  ItemWaitlistResources  $resources  The answer for each.
     */
    public function __construct(
        private ItemWaitlistReader $reader,
        private ItemWaitlistResources $resources,
    ) {}

    /**
     * One page of the person's entries.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return ItemWaitlistEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): ItemWaitlistEntryList|Refusal
    {
        $page = $this->reader->page(null, $personId, null, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ItemWaitlistEntryList($this->resources->of($page->items, Caller::of($request)), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
