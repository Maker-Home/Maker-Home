<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\ItemInclude;
use App\Enums\Items\ItemWaitlistEntryState;
use App\Http\Resources\ItemWaitlists\ItemWaitlistEntryList;
use App\Models\Items\Item;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The waitlist of an extra item as an include of its read (docs/design.md API-25, R577, SVC-10): the first page of
 * its entries in every state, in line order, the first to join first, two hundred to a page, which
 * listItemWaitlistEntries goes on from. Both build their page here, so a page and its cursor are the same wherever
 * they are read; the list alone takes a state besides. An entry whose person the caller may not see is left out.
 */
final readonly class ItemWaitlistEntriesInclude implements RecordInclude
{
    /** How many entries the include holds: a waitlist's whole line, as the item's page shows it. */
    public const int SIZE = 200;

    /** The most statements a page is read in, its total included. */
    private const int STATEMENTS = 12;

    /**
     * @param  ItemWaitlistReader  $reader  The entries.
     * @param  ItemWaitlistResources  $resources  The answer for each.
     */
    public function __construct(
        private ItemWaitlistReader $reader,
        private ItemWaitlistResources $resources,
    ) {}

    /**
     * One page of the item's entries, in one state or all.
     *
     * @param  Item  $item  The item.
     * @param  ?ItemWaitlistEntryState  $state  The state asked for; null for every entry.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @return ItemWaitlistEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Item $item, ?ItemWaitlistEntryState $state, PageRequest $page, Caller $caller): ItemWaitlistEntryList|Refusal
    {
        $found = $this->reader->page($item, null, $state, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return new ItemWaitlistEntryList($this->resources->of($found->items, $caller), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: waitlistEntries.
     */
    #[\Override]
    public function name(): ItemInclude
    {
        return ItemInclude::WaitlistEntries;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersItemWaitlistEntryView];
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
     * The entries, their people and offers, and what the caller sees of those people, read once for the page however many rows it holds. Two more count the list's total.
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
        return 'listItemWaitlistEntries';
    }

    /**
     * 200, as the page that draws them shows a page of them.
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
    public function resolve(object $record, Caller $caller): ItemWaitlistEntryList|Refusal
    {
        if (! $record instanceof Item) {
            throw new \LogicException('The waitlistEntries are an include of an item.');
        }

        return $this->page($record, null, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
