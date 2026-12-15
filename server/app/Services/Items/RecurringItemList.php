<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Items\RecurringItem;
use App\Services\People\PersonListVisibility;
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
 * given. A holding's place is given only to a caller who sees the account of everyone and holds the permission to view people, filtered
 * or not, since its place, its total and its neighbors' names would otherwise tell what the rows leave out.
 * Any other caller is refused, naming the permission that would show the first session they do not see for
 * everyone, and the refusal is counted as a security event once the operation's transaction has ended. An
 * item a filter names that is not on file keeps no holding, as any filter by id only narrows the list (API-5).
 */
final readonly class RecurringItemList
{
    /** What a filter of the list asks the caller to see of everyone. */
    private const array FILTERED = [VisibilityClass::Account];

    /** What a holding's place asks the caller to see of everyone: every holder's account. */
    private const array PLACED = [VisibilityClass::Account];

    /**
     * @param  RecurringItemReader  $reader  The holdings' query.
     * @param  Items  $items  The item a filter names.
     * @param  Authorizer  $permissions  Whether the caller sees a class of everyone.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  PersonListVisibility  $people  Whether the caller's words reach a holder's legal name and email address.
     * @param  CursorPager  $pager  A holding's neighbors.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private Items $items,
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private PersonListVisibility $people,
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
     *                                     roles would let them and those powers are not live; `invalidArgument` for a cursor this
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
     *                                          account of every holder or the permission to view people, or `secondFactorNeeded`
     *                                          where only their roles would let them and those powers are not
     *                                          live.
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
            $everyone = $this->permissions->checkAllRecords($caller, $class->getVisibilityPermission());
            if ($everyone !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->countPermissionRefusal($caller->logName());
                });

                return $everyone;
            }
        }
        $itemKey = null;
        if ($filters->itemId !== null) {
            // A filter by id only narrows the list: an item of none keeps no holding, as no row has the key 0.
            $itemKey = $this->items->find($filters->itemId)->id ?? 0;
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
