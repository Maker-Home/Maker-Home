<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiPool;
use App\ApiClient\DiscountCodeClaimList as DiscountCodeClaims;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The claims of one discount code as the list declares itself (docs/design.md ADM-1, PAY-17,
 * listDiscountCodeClaims): the order a claim was made for, as text, shown from the start. Its route is the
 * code's page ({@see ShowDiscountCode}), whose section Claims draws it, so the list's filter and page stand
 * in the query of the code's own address; the route takes the code's id, the filter of the code, set
 * elsewhere, which the list's reader takes from the path. It has no search, no orders, no built-in views,
 * no report and no stepping. The contract names no permission on its filter. It asks the API for a page of
 * the list with the query as the list's reader kept it, in the round the code's page reads together.
 */
final readonly class DiscountCodeClaimList
{
    /** The named route of the list, the code's page, which takes the code's id. */
    public const string ROUTE = 'admin.discountCodes.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listDiscountCodeClaims';

    /** The route's parameter: the code's id. */
    public const string PARAMETER = 'discountCodeId';

    /**
     * @param  ApiPool  $pool  The page's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminDiscountCodesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::text('orderReference', 'Order')->shownFromStart(),
                ListFilter::record(self::PARAMETER, 'Discount code', null)->setElsewhere(),
            ],
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * A page of the code's claims, added to the reads sent together and not yet sent.
     *
     * @param  string  $discountCodeId  The code's id.
     * @param  ListQuery  $query  The list's query, its page included.
     * @return PendingCall<DiscountCodeClaims>
     */
    public function ask(string $discountCodeId, ListQuery $query): PendingCall
    {
        return $this->pool->listDiscountCodeClaims($discountCodeId, $query->get('orderReference'), $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }
}
