<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Requests\Areas\ListAreasRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Services\Areas\AreaList;
use App\Services\Places\PlaceResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the areas (docs/design.md ACC-29, ACC-12, D285): every area the caller may see, retired ones
 * included, by name, each with the area it is inside, its address and whether it is in service, each
 * read up the tree. The Areas page reads it and draws the tree, and so do the forms that locate hardware,
 * say which area a tool belongs to and choose the area another goes inside. An area's steward is given
 * their own area and every area inside it alone. Asked for the areas the caller may manage, it gives
 * those alone, which the dialog that deletes an area offers to take what is inside. A row does not carry the
 * hardware located there, which an area's read does. The page, its sight and its filters are the list's one
 * query ({@see AreaList}), which an area's place in the list reads too.
 */
final readonly class ListAreas
{
    /**
     * @param  AreaList  $list  The list as the caller is given it.
     * @param  PlaceResources  $resources  Each row.
     */
    public function __construct(
        private AreaList $list,
        private PlaceResources $resources,
    ) {}

    /**
     * One page of the areas.
     *
     * @param  ListAreasRequest  $request  The filters and the page.
     * @return Page<AccessArea>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListAreasRequest $request): Page|Refusal
    {
        $page = $this->list->page($request->page(), $request->listFilters(), Caller::of($request));
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->areaRows($page->items));
    }
}
