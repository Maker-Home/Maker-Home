<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Programs\RosterType;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;
use App\Support\Sessions\RosterType as DeclaredRosterType;
use App\Support\Sessions\RosterTypes;

/**
 * List the roster types a program may choose among (EVT-1): each page a session's instructors
 * may use for its people, as the parts declare them, in the order declared, each by its key and its name.
 * Every caller who may read every program is answered the same. Held whole and paged by the shared pager.
 */
final readonly class ListRosterTypes
{
    /**
     * @param  RosterTypes  $types  The roster types declared.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private RosterTypes $types,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the roster types declared now.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<RosterType>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $sliced = $this->pager->slice($this->types->all(), $request->page(), static fn (DeclaredRosterType $type): string => $type->key, boundTo: 'rosterTypes');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(RosterType::of(...), $sliced->items));
    }
}
