<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\DiscountCodeList as DiscountCodePage;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of every discount code as it declares itself (docs/design.md ADM-1, PAY-17, listDiscountCodes,
 * readDiscountCodeNeighbors): no filter, no search and no order of its own, the newest first, its page
 * alone in its address. It draws no bar. A code's page opened from it steps through it, its neighbors read
 * from the server with nothing but the code's id.
 */
final readonly class DiscountCodeList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.discountCodes.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listDiscountCodes';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a code's neighbors.
     */
    public function __construct(
        private ApiClient $api,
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
            neighbors: self::class,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): DiscountCodePage|Refusal
    {
        return $this->api->listDiscountCodes($query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a code's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The code's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readDiscountCodeNeighbors($recordId);
    }
}
