<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ClosureList as ClosurePage;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of every closure as it declares itself (docs/design.md ADM-1, EVT-27, listClosures,
 * readClosureNeighbors): no filter, no search and no order of its own, the newest first, lifted and ended
 * closures included, its page alone in its address. It draws no bar. A closure's page opened from it steps
 * through it, its neighbors read from the server with nothing but the closure's id.
 */
final readonly class ClosureList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.closures.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listClosures';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a closure's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which ClosuresAdminServiceProvider registers.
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
    public function page(ListQuery $query): ClosurePage|Refusal
    {
        return $this->api->listClosures($query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a closure's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The closure's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readClosureNeighbors($recordId);
    }
}
