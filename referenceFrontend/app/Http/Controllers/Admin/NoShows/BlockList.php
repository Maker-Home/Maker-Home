<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationBlockList;
use App\ApiClient\RegistrationBlockStatus;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;
use App\Support\Admin\NoShowWords;

/**
 * The list of blocks from registering for missed classes as it declares itself (docs/design.md ADM-1,
 * EVT-21, listRegistrationBlocks): its one filter, the status, shown from the start with
 * `events.registrationBlock.view`, and the built-in views Waiting and Active. It has no search, no orders
 * and no report, since the API has none of them for blocks. A block's page steps through it
 * (readRegistrationBlockNeighbors). It asks the API for a page of the list, and for a block's neighbors in it,
 * with the query as the list's reader kept it.
 */
final readonly class BlockList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.noShows.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listRegistrationBlocks';

    /** The address's field of the status. */
    public const string STATUS = 'status';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a block's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which NoShowsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::choice(self::STATUS, 'Status', NoShowWords::statuses(), 'listRegistrationBlocks')->shownFromStart(),
            ],
            views: [
                new BuiltInView('Waiting', [self::STATUS => RegistrationBlockStatus::Pending->value]),
                new BuiltInView('Active', [self::STATUS => RegistrationBlockStatus::Active->value]),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): RegistrationBlockList|Refusal
    {
        return $this->api->listRegistrationBlocks(...self::filters($query), cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a block's neighbors in the list, with the filter the list's address holds.
     *
     * @param  string  $recordId  The block's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readRegistrationBlockNeighbors($recordId, ...self::filters($query));
    }

    /**
     * The list's filter as the address holds it, by the name of the API's field: the one place a page of the
     * list and a block's neighbors in it both take it from, so the two cannot part.
     *
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return array{status: ?string}
     */
    private static function filters(ListQuery $query): array
    {
        return ['status' => $query->get(self::STATUS)];
    }
}
