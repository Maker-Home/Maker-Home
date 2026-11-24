<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Contracts\Permissions\LimitedReach;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\ListAreasRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Services\Areas\Areas;
use App\Services\Places\PlaceAnswers;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the areas (docs/design.md ACC-29, ACC-12, D285): every area the caller may see, retired ones
 * included, by name, each with the area it is inside, its address and whether it is in service, each
 * read up the tree. The Areas page reads it and draws the tree, and so do the forms that locate hardware,
 * say which area a tool belongs to and choose the area another goes inside. An area's steward is given
 * their own area and every area inside it alone. Asked for the areas the caller may manage, it gives
 * those alone, which the dialog that deletes an area offers to take what is inside. A row does not carry the hardware located there, which
 * an area's read does.
 */
final readonly class ListAreas
{
    /**
     * @param  Areas  $areas  The areas, the area a filter names, and the areas a limited caller reaches.
     * @param  PlaceAnswers  $answers  Each row.
     * @param  LimitedReach  $limits  Which areas a limited caller's holdings name.
     */
    public function __construct(
        private Areas $areas,
        private PlaceAnswers $answers,
        private LimitedReach $limits,
    ) {}

    /**
     * One page of the areas.
     *
     * @param  ListAreasRequest  $request  The filters and the page.
     * @return Page<AccessArea>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListAreasRequest $request): Page|Refusal
    {
        $within = $this->limits->limitedTo(Caller::of($request), Permission::AccessAreaView, HoldingLimitType::Area);
        $parent = $request->parentId() === null ? null : $this->areas->record($request->parentId());
        if ($request->parentId() !== null && $parent === null) {
            return new Page([], null);
        }
        $keys = $within === null ? null : $this->areas->keysWithin($within);
        if ($request->manageable()) {
            $managed = $this->limits->limitedTo(Caller::of($request), Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit, HoldingLimitType::Area);
            if ($managed !== null) {
                $managedKeys = $this->areas->keysWithin($managed);
                $keys = $keys === null ? $managedKeys : array_values(array_intersect($keys, $managedKeys));
            }
        }
        $page = $this->areas->page($request->page(), $keys, $parent, $request->inService());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->areaRows($page->items), $page->nextCursor);
    }
}
