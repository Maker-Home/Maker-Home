<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiPool;
use App\ApiClient\DirectorySyncList as DirectorySyncPage;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of directory syncs as it declares itself (docs/design.md ADM-1, SLK-4, listDirectorySyncs,
 * readDirectorySyncNeighbors): no filter, no search and no order of its own, by the channel's name, its page
 * alone in its address. It draws no bar. A directory sync's page opened from it steps through it, its
 * neighbors read from the server with nothing but the directory sync's id.
 */
final readonly class DirectorySyncList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.directorySyncs.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listDirectorySyncs';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminDirectorySyncsServiceProvider registers.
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
     * Ask for a page of the list, sent with the page's other reads.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     * @return PendingCall<DirectorySyncPage>
     */
    public function askPage(ListQuery $query): PendingCall
    {
        return $this->pool->listDirectorySyncs(cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a directory sync's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The directory sync's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readDirectorySyncNeighbors($recordId);
    }
}
