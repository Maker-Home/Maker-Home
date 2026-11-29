<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PaymentReportsRefundOrderList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of stuck refunds as it declares itself (docs/design.md ADM-1, PAY-10, PAY-16, listRefundOrders
 * with `stuck=true`, readRefundOrderNeighbors): every refund sent or pending at its payment company past the
 * age the server counts, the newest first. Its page sets `stuck` by its route, so its address holds its page
 * alone: no filter, no search and no order of its own. It draws no bar. A refund's page opened from it steps
 * through it, its neighbors read from the server among the stuck refunds alone.
 */
final readonly class StuckRefundList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.refundOrders.stuck';

    /** The operation that answers the list. */
    public const string OPERATION = 'listRefundOrders';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a refund's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminPaymentsServiceProvider registers.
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
    public function page(ListQuery $query): PaymentReportsRefundOrderList|Refusal
    {
        return $this->api->listRefundOrders(stuck: true, cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a refund's neighbors among the stuck refunds.
     *
     * @param  string  $recordId  The refund order's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readRefundOrderNeighbors($recordId, stuck: true);
    }
}
