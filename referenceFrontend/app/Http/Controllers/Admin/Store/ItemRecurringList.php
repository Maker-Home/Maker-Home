<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\MembershipBiller;
use App\ApiClient\PermissionKey;
use App\ApiClient\RecurringItemList;
use App\ApiClient\RecurringItemState;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\BillingSwitch\BillerSwitchWords;
use App\Support\Admin\ItemWords;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The recurring items of one Store item, as the list on the item's page declares itself (docs/design.md
 * ADM-1, SVC-4, listRecurringItems): a search of the holder's name or email address; the item, by its id
 * in the page's path, the filter of the record set elsewhere; then the status, whether it was given under
 * an item's included units, and who bills it, each shown from the start, with the permission the contract
 * names for their fields. Its report, `recurringItemList`, takes the same search and filters by the same
 * names, so its Views menu holds the saved views of that report made on this item's page. It has no
 * orders, since the operation takes none, no built-in views and no stepping. It asks the API for a page of
 * the list with the query as the list's reader kept it.
 */
final readonly class ItemRecurringList
{
    /** The named route of the item's page, which holds the list. */
    public const string ROUTE = 'admin.store.show';

    /** The route's parameter: the item's id. */
    public const string PARAMETER = 'itemId';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'recurringItemList';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminItemsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        foreach (RecurringItemState::cases() as $state) {
            $states[$state->value] = ItemWords::state($state);
        }
        $billers = [];
        foreach (MembershipBiller::cases() as $biller) {
            $billers[$biller->value] = BillerSwitchWords::biller($biller);
        }
        $membership = PermissionKey::MembersMembershipView;

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listRecurringItems',
            report: self::REPORT,
            search: ListFilter::text('search', 'Name or email', $membership),
            filters: [
                ListFilter::record(self::PARAMETER, 'Item', null, $membership)->setElsewhere(),
                ListFilter::choice('state', 'Status', $states, $membership)->shownFromStart(),
                ListFilter::yesOrNo('included', 'Included', $membership)->shownFromStart(),
                ListFilter::choice('billedBy', 'Billed by', $billers, $membership)->shownFromStart(),
            ],
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, the item and its page included.
     */
    public function page(ListQuery $query): RecurringItemList|Refusal
    {
        return $this->api->listRecurringItems(
            search: $query->get('search'),
            itemId: $query->get(self::PARAMETER),
            state: RecurringItemState::tryFrom($query->get('state') ?? ''),
            included: $query->bool('included'),
            billedBy: MembershipBiller::tryFrom($query->get('billedBy') ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
        );
    }
}
