<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Items\RecurringItem;
use App\Services\People\PersonListSight;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Items\RecurringItemFilter;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The list of holdings as a caller is given it (docs/design.md SVC-7, SVC-12, ADM-1, SEC-10, SEC-28): one page
 * of it, and a holding's place in it, both read from one query ({@see RecurringItemReader::listQuery()}) with
 * the filters made in one place ({@see filter()}), which holds the list's sight and its refusals and nowhere
 * else.
 *
 * Every field of a holding is its holder's account, and its row names its holder, so the answer writer leaves
 * a row out of a page where the caller may not be given that holder (SEC-10). A filter is therefore taken only
 * from a caller who sees the account of everyone, as the list of people refuses a filter on a field the caller
 * may not see: a page's size would otherwise tell how many holdings the filter keeps that the caller is not
 * given. A holding's place is given only to a caller who sees the account and the name of everyone, filtered
 * or not, since its place, its total and its neighbors' names would otherwise tell what the rows leave out.
 * Any other caller is refused, naming the permission that would show the first class they do not see for
 * everyone, and the refusal is counted as a security event once the operation's transaction has ended. An
 * item a filter names that is not on file is refused, after the sight.
 */
final readonly class RecurringItemList
{
    /** What a filter of the list asks the caller to see of everyone. */
    private const array FILTERED = [VisibilityClass::Account];

    /** What a holding's place asks the caller to see of everyone: every holder's account, and their name. */
    private const array PLACED = [VisibilityClass::Account, VisibilityClass::Name];

    /**
     * @param  RecurringItemReader  $reader  The holdings' query.
     * @param  Items  $items  The item a filter names.
     * @param  PermissionAnswer  $permissions  Whether the caller sees a class of everyone.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  PersonListSight  $people  Whether the caller's words reach a holder's legal name and email address.
     * @param  CursorPager  $pager  A holding's neighbors.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private Items $items,
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private PersonListSight $people,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the list as the caller is given it, the oldest first.
     *
     * @param  RecurringItemListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @param  PageRequest  $page  The page.
     * @return Page<RecurringItem>|Refusal A refusal: `permissionMissing` for a filter from a caller who does not
     *                                     see every holder's account, or `secondFactorNeeded` where only their
     *                                     roles would let them and those powers are not live; `unknownReference`
     *                                     naming `itemId` for an item not on file; `malformed` for a cursor this
     *                                     list did not give.
     */
    public function page(RecurringItemListFilters $filters, Caller $caller, PageRequest $page): Page|Refusal
    {
        $filter = $this->filter($filters, $caller, $filters->asked() ? self::FILTERED : []);
        if ($filter instanceof Refusal) {
            return $filter;
        }

        return $this->reader->page($filter, $page);
    }

    /**
     * A holding's place in the list as {@see self::page()} gives it, from the same query: the holdings on either
     * side, its place and the total. One the filters do not keep holds its place by its row key and is not in
     * the list.
     *
     * @param  RecurringItemListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @param  RecurringItem  $holding  The holding.
     * @return Neighbors<RecurringItem>|Refusal A refusal: `permissionMissing` for a caller who does not see the
     *                                          account and the name of every holder, or `secondFactorNeeded`
     *                                          where only their roles would let them and those powers are not
     *                                          live; `unknownReference` naming `itemId` for an item not on file.
     */
    public function neighbors(RecurringItemListFilters $filters, Caller $caller, RecurringItem $holding): Neighbors|Refusal
    {
        $filter = $this->filter($filters, $caller, self::PLACED);
        if ($filter instanceof Refusal) {
            return $filter;
        }
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->reader->listQuery($filter);

        /** @var Neighbors<RecurringItem> */
        return $this->pager->neighbors($query, $holding);
    }

    /**
     * The filters as the holdings' query takes them, for a caller who sees these classes of everyone.
     *
     * @param  RecurringItemListFilters  $filters  The filters.
     * @param  Caller  $caller  Who is asking.
     * @param  list<VisibilityClass>  $classes  What the caller must see of everyone, in the order asked.
     * @return RecurringItemFilter|Refusal A refusal, counted where it is for a class the caller does not see.
     */
    private function filter(RecurringItemListFilters $filters, Caller $caller, array $classes): RecurringItemFilter|Refusal
    {
        foreach ($classes as $class) {
            $everyone = $this->permissions->holdsForEveryRecord($caller, $class->seenWith());
            if ($everyone !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->refusedPermission($caller->logName());
                });

                return $everyone;
            }
        }
        $itemKey = null;
        if ($filters->itemId !== null) {
            $item = $this->items->find($filters->itemId);
            if ($item === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That service was not found.', 'itemId names no service.', ['itemId' => 'No such service.']);
            }
            $itemKey = $item->id;
        }

        return new RecurringItemFilter(
            itemKey: $itemKey,
            state: $filters->state,
            expiringBefore: $filters->expiringBefore,
            included: $filters->included,
            billedBy: $filters->billedBy,
            words: $filters->words,
            searchesProfile: $filters->words !== [] && $this->people->searchesProfile($caller),
        );
    }
}
