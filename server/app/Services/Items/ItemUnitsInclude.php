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
use App\Support\Refusal;

/**
 * The numbered units of an extra item as an include of its read (docs/design.md API-25, R577, SVC-1, SVC-12): the
 * first page of every unit, retired ones included, the oldest first, fifty to a page, which listItemUnits goes on
 * from. Both build their page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class ItemUnitsInclude implements RecordInclude
{
    /** How many units the include holds, as the item's page shows a page of them. */
    public const int SIZE = 50;

    /** The most statements a page is read in, its total included. */
    private const int STATEMENTS = 8;

    /**
     * @param  ItemUnits  $units  The units.
     * @param  ItemAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ItemUnits $units,
        private ItemAnswers $answers,
    ) {}

    /**
     * One page of the item's units.
     *
     * @param  Item  $item  The item.
     * @param  PageRequest  $page  The page asked for.
     * @return ItemUnitList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Item $item, PageRequest $page): ItemUnitList|Refusal
    {
        $found = $this->units->page($item, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return new ItemUnitList($this->answers->units($item, $found->items), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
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
    public function namesClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The units, which of them are held and by whom, and the page's cursor, read once for the page however many rows it holds. Two more count the list's total.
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
    public function continuedBy(): string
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
    public function give(object $record, Caller $caller): ItemUnitList|Refusal
    {
        if (! $record instanceof Item) {
            throw new \LogicException('The units are an include of an item.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true));
    }
}
