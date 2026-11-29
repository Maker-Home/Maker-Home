<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\BroadcastList;
use App\ApiClient\BroadcastStatus;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of broadcasts as it declares itself (docs/design.md ADM-1, MSG-4, listBroadcasts): its one
 * filter, the status, shown from the start. It has no search, no orders, no built-in views, no report and
 * no stepping, since the operation takes none of them. It asks the API for a page of the list with the
 * query as the list's reader kept it.
 */
final readonly class BroadcastsList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.broadcasts.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listBroadcasts';

    /** How many broadcasts a page of the list shows. */
    private const int PAGE_SIZE = 50;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminBroadcastsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice('status', 'Status', BroadcastWords::STATUSES)->shownFromStart(),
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
        return $this->api->listBroadcasts(
            BroadcastStatus::tryFrom($query->get('status') ?? ''),
            $query->get(ListDeclaration::CURSOR),
            self::PAGE_SIZE,
            returnTotalSize: true,
        );
    }
}
