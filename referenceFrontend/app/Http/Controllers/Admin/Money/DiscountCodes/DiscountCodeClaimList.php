<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\DiscountCodeClaimList as DiscountCodeClaims;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The claims of one discount code as the list declares itself (docs/design.md ADM-1, PAY-17,
 * listDiscountCodeClaims): the order a claim was made for, as text, shown from the start. Its route takes
 * the code's id, the filter of the code, set elsewhere, which the list's reader takes from the path. It has no search, no orders, no built-in views, no report
 * and no stepping. The contract names no permission on its filter. It asks the API for a page of the list
 * with the query as the list's reader kept it.
 */
final readonly class DiscountCodeClaimList
{
    /** The named route of the list, which takes the code's id. */
    public const string ROUTE = 'admin.discountCodes.claims';

    /** The route's parameter: the code's id. */
    public const string PARAMETER = 'discountCodeId';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminDiscountCodesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listDiscountCodeClaims',
            filters: [
                ListFilter::text('orderReference', 'Order')->shownFromStart(),
                ListFilter::record(self::PARAMETER, 'Discount code', null)->setElsewhere(),
            ],
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * A page of the code's claims.
     *
     * @param  string  $discountCodeId  The code's id.
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(string $discountCodeId, ListQuery $query): DiscountCodeClaims|Refusal
    {
        return $this->api->listDiscountCodeClaims($discountCodeId, $query->get('orderReference'), $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }
}
