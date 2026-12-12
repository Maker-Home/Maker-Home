<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\ItemInclude;
use App\Http\Resources\Items\ItemUnitList;
use App\Models\Items\Item;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Items\ItemUnitFilter;
use App\Support\Refusal;

/**
 * The numbered units of an extra item as an include of its read (docs/design.md API-25, R577, SVC-1, SVC-12,
 * SVC-14): the first page of every unit, retired ones included, in the list's order, fifty to a page, which
 * listItemUnits goes on from. Both build their page here, so a page and its cursor are the same wherever they
 * are read. Where every unit of the item stands is worked out once for a page, before it is cut, so a filter
 * on the states and the rows' states are the one decider's.
 */
final readonly class ItemUnitsInclude implements RecordInclude
{
    /** How many units the include holds, as the item's page shows a page of them. */
    public const int SIZE = 50;

    /**
     * The most statements a page is read in, its total included, as counted: 17 that do not grow with the page
     * (every unit of the item, the holdings that hold them read whole, the live offers, the page with its cursor
     * and its two totals, and whether the caller reads every holding), and, for a caller who reads holdings only
     * through a relationship to them, the permission function's 2 for each held unit on a page of
     * {@see self::SIZE}. A caller who reads every holding is answered in 28.
     */
    private const int STATEMENTS = 17 + 2 * self::SIZE;

    /**
     * @param  ItemUnits  $units  The units.
     * @param  ItemResources  $resources  The answer for each.
     * @param  UnitStates  $states  Where each unit stands today.
     */
    public function __construct(
        private ItemUnits $units,
        private ItemResources $resources,
        private UnitStates $states,
    ) {}

    /**
     * One page of the item's units.
     *
     * @param  Item  $item  The item.
     * @param  PageRequest  $page  The page asked for.
     * @param  ItemUnitFilter  $filter  What the list is kept to.
     * @param  Caller  $caller  Who is calling, who is given a unit's holder only where they may read the holding.
     * @return ItemUnitList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Item $item, PageRequest $page, ItemUnitFilter $filter, Caller $caller): ItemUnitList|Refusal
    {
        $states = $this->states->of($item);
        $found = $this->units->page($item, $page, $filter, $states);
        if ($found instanceof Refusal) {
            return $found;
        }

        return new ItemUnitList($this->resources->units($item, $found->items, $states, $caller), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: units.
     */
    #[\Override]
    public function name(): ItemInclude
    {
        return ItemInclude::Units;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersItemUnitView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: the list names no private class of a person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Every unit of the item with the holdings that hold them read whole and the live offers of its waitlist,
     * the page and its cursor, the list's total and whether the caller may read every holding, read once for the
     * page; and, for a caller who reads holdings only through a relationship, the permission function's two for
     * each held unit on the page (see {@see self::STATEMENTS}).
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listItemUnits';
    }

    /**
     * 50, as the page that draws them shows a page of them.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page, with the list's total.
     *
     * @param  object  $record  The item, an {@see Item}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not an item.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): ItemUnitList|Refusal
    {
        if (! $record instanceof Item) {
            throw new \LogicException('The units are an include of an item.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), new ItemUnitFilter, $caller);
    }
}
