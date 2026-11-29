<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PaymentsChargeList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of stuck charges as it declares itself (docs/design.md ADM-1, PAY-16, listCharges
 * with `stuck=true`, readChargeNeighbors): every charge sent or pending at its payment company past the
 * age the server counts, the newest first. Its page sets `stuck` by its route, so its address holds its page
 * alone: no filter, no search and no order of its own. It draws no bar. A charge's page opened from it steps
 * through it, its neighbors read from the server among the stuck charges alone.
 */
final readonly class StuckChargeList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.charges.stuck';

    /** The operation that answers the list. */
    public const string OPERATION = 'listCharges';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a charge's neighbors.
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
    public function page(ListQuery $query): PaymentsChargeList|Refusal
    {
        return $this->api->listCharges(stuck: true, cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a charge's neighbors among the stuck charges.
     *
     * @param  string  $recordId  The charge's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readChargeNeighbors($recordId, stuck: true);
    }
}
