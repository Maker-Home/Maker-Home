<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiPool;
use App\ApiClient\MembershipBiller;
use App\ApiClient\RecurringItemList;
use App\ApiClient\RecurringItemState;
use App\ApiClient\Refusal;
use App\Support\Admin\ItemWords;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\ListReader;

/**
 * The storage billed at the store as it declares itself, a list of recurring items (ADM-1,
 * MIG-28, listRecurringItems): where a holding stands today and whether its latest term was included,
 * shown from the start; the item, by its id, and the day the paid days end before, under Add filter; and
 * who bills it, which the page fixes to the store ({@see fixed()}), as a record's page fixes its record,
 * so the bar draws no pill for it and a saved view keeps it. Each filter is shown to a person
 * who may call `listMemberships`, which asks the permission the contract shows it with. It has no search, no orders, no stepping and no
 * built-in views, since the operation takes no search or order and the server has no read of a holding's
 * neighbors. Its report, `recurringItemList`, takes its filters by the same names, so its Views menu holds
 * the person's own saved views and those others share.
 */
final readonly class StorageAtTheStoreList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.billingSwitch.storage';

    /** The operation that answers the list. */
    public const string OPERATION = 'listRecurringItems';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'recurringItemList';

    /** The address's field of who bills a holding, which the page fixes. */
    public const string BILLED_BY = 'billedBy';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminBillingSwitchServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        foreach (RecurringItemState::cases() as $state) {
            $states[$state->value] = ItemWords::state($state);
        }
        $membership = 'listMemberships';

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            report: self::REPORT,
            filters: [
                ListFilter::choice('state', 'Status', $states, $membership)->shownFromStart(),
                ListFilter::yesOrNo('included', 'Included', $membership)->shownFromStart(),
                ListFilter::text('itemId', 'Item', $membership),
                ListFilter::text('expiringBefore', 'Paid days end before', $membership),
                ListFilter::choice(self::BILLED_BY, 'Billed by', [MembershipBiller::ImportSource->value => 'The store'], $membership)->setElsewhere(),
            ],
        );
    }

    /**
     * The list's query with who bills it fixed to the store, whatever the address said of it: the page lists
     * the storage the store still bills, and nothing else.
     *
     * @param  ListDeclaration  $list  The list's declaration.
     * @param  ListQuery  $query  The query as the list's reader kept it.
     */
    public static function fixed(ListDeclaration $list, ListQuery $query): ListQuery
    {
        $cursor = $query->get(ListDeclaration::CURSOR);

        return ListReader::read($list, [...$query->with([self::BILLED_BY => MembershipBiller::ImportSource->value]), ...($cursor === null ? [] : [ListDeclaration::CURSOR => $cursor])]);
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): RecurringItemList|Refusal
    {
        return $this->pool->listRecurringItems(
            itemId: $query->get('itemId'),
            state: RecurringItemState::tryFrom($query->get('state') ?? ''),
            until: self::dayBefore($query->get('expiringBefore')),
            included: $query->bool('included'),
            billedBy: MembershipBiller::tryFrom($query->get(self::BILLED_BY) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * The last day a holding's paid days may end on, the day before the one the page's field names, as the
     * list takes a range of days with its last day in; a value that is no day is sent unchanged, for the list to
     * refuse.
     *
     * @param  ?string  $before  The page's field, a day `Y-m-d`; null where none is given.
     */
    private static function dayBefore(?string $before): ?string
    {
        $day = $before === null ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $before);

        return $day === false || $day->format('Y-m-d') !== $before ? $before : $day->modify('-1 day')->format('Y-m-d');
    }
}
