<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\RecurringItems\RecurringItem;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\RecurringItemFilter;
use App\Support\Refusal;

/**
 * A person's holdings of extra items as an include of their read (docs/design.md API-25, R577, SVC-2, SVC-8):
 * the first page of the list of those they hold and those they are billed for, ended ones included, the
 * oldest first, at the list's own default size, which listPersonRecurringItems goes on from. Both build their
 * page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class PersonRecurringItemsInclude implements RecordInclude
{
    /**
     * @param  RecurringItemReader  $reader  The holdings.
     * @param  RecurringItemResources  $resources  The answer for each.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private RecurringItemResources $resources,
    ) {}

    /**
     * One page of the holdings the person holds or is billed for.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RecurringItem>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $found = $this->reader->page(new RecurringItemFilter(holderOrPayerKey: $person->id), $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->resources->holdings($found->items));
    }

    /**
     * Its name: recurringItems.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::RecurringItems;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersRecurringItemView, Permission::MembersRecurringItemMineView];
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
     * None: the list names no private class of the person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Eleven: the page, and each fact its rows name, read once for the whole page. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 11;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonRecurringItems';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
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
     * The first page of the person's holdings, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<RecurringItem>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The holdings of extra items are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
