<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\UnitState;
use App\Support\Admin\ItemWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;

/**
 * The units board as its bar declares it (docs/design.md SVC-14, ADM-1, listItemUnits): three pills shown
 * from the start, Item, a choice of the items with numbered units, read when the pill opens
 * ({@see ItemChoices}), State, one of the six states, and Location, typed; no search, no order and no views,
 * since the board's units are listed in the one order the operation states. The address holds the three.
 */
final readonly class UnitsBoardList
{
    /** The named route of the board. */
    public const string ROUTE = 'admin.store.units';

    /** The operation that answers the board's units. */
    public const string OPERATION = 'listItemUnits';

    /** The address's field of the item. */
    public const string ITEM = 'itemId';

    /** The address's field of the state, as the operation takes it. */
    public const string STATE = 'state';

    /** The address's field of the location, as the operation takes it. */
    public const string LOCATION = 'location';

    /**
     * The list's declaration, which AdminItemsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        foreach (UnitState::cases() as $state) {
            if ($state !== UnitState::OutOfUse) {
                $states[$state->value] = ItemWords::unitState($state);
            }
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::record(self::ITEM, 'Item', ItemChoices::class)->shownFromStart(),
                ListFilter::choice(self::STATE, 'State', $states)->shownFromStart(),
                ListFilter::text(self::LOCATION, 'Location')->shownFromStart(),
                ListFilter::retired(),
            ],
            views: [BuiltInView::retired()],
        );
    }
}
