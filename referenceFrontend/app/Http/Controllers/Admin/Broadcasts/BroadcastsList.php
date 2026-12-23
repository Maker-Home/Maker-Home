<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiPool;
use App\ApiClient\BroadcastList;
use App\ApiClient\BroadcastStatus;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of broadcasts as it declares itself (ADM-1, MSG-4), read a page at a time with the query as the
 * list's reader kept it.
 *
 * It has no search, no orders, no built-in views and no report, since the operation takes none of them. A
 * broadcast's page steps through it under the same status.
 */
final readonly class BroadcastsList implements NeighborsRead
{
    /** The address's field of the status. */
    public const string STATUS = 'status';

    /** The named route of the list. */
    public const string ROUTE = 'admin.broadcasts.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listBroadcasts';

    /** How many broadcasts a page of the list shows. */
    private const int PAGE_SIZE = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a broadcast's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::choice(self::STATUS, 'Status', BroadcastWords::STATUSES)->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): BroadcastList|Refusal
    {
        return $this->pool->listBroadcasts(
            BroadcastStatus::tryFrom($query->get(self::STATUS) ?? ''),
            $query->get(ListDeclaration::CURSOR),
            self::PAGE_SIZE,
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for a broadcast's neighbors in the list under its status.
     *
     * @param  string  $recordId  The broadcast's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readBroadcastNeighbors($recordId, BroadcastStatus::tryFrom($query->get(self::STATUS) ?? ''));
    }
}
