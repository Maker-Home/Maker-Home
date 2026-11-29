<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PaymentReportsDisputeList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of disputes as it declares itself (docs/design.md ADM-1, PAY-11, listDisputes): its one filter,
 * whether a dispute is open, yes or no, shown from the start to a person who may call `readAccount`,
 * which asks the permission the contract names for its field, and the built-in view Open. It has no search,
 * no orders and no report, since the operation takes none of them. A dispute's page steps through it
 * (readDisputeNeighbors). It asks the API for a page of the list, and for a dispute's neighbors in it, with the
 * query as the list's reader kept it.
 */
final readonly class DisputeList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.disputes.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listDisputes';

    /** The address's field of whether a dispute is open. */
    public const string OPEN = 'open';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a dispute's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminDisputesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::yesOrNo(self::OPEN, 'Open', 'readAccount')->shownFromStart(),
            ],
            views: [
                new BuiltInView('Open', [self::OPEN => 'yes']),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): PaymentReportsDisputeList|Refusal
    {
        return $this->api->listDisputes(...self::filters($query), cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a dispute's neighbors in the list, with the filter the list's address holds.
     *
     * @param  string  $recordId  The dispute's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readDisputeNeighbors($recordId, ...self::filters($query));
    }

    /**
     * The list's filter as the address holds it, by the name of the API's field: the one place a page of the
     * list and a dispute's neighbors in it both take it from, so the two cannot part.
     *
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return array{open: ?bool}
     */
    private static function filters(ListQuery $query): array
    {
        return ['open' => $query->bool(self::OPEN)];
    }
}
