<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\MailingListViewList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of mailing lists as it declares itself (docs/design.md ADM-1, MSG-3, listMailingLists,
 * readMailingListNeighbors): no filter, no search and no order of its own, the first made first, retired lists
 * included, its page alone in its address. It draws no bar. A mailing list's page opened from it steps through
 * it, its neighbors read from the server with nothing but the list's id, which steps a caller through exactly
 * the lists the list gives them.
 */
final readonly class MailingListList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.mailingLists.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listMailingLists';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a list's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminMailingListsServiceProvider registers.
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
    public function page(ListQuery $query): MailingListViewList|Refusal
    {
        return $this->api->listMailingLists(cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a list's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The list's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readMailingListNeighbors($recordId);
    }
}
