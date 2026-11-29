<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\QueueItemList;
use App\ApiClient\QueueKey;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of a queue's items as it declares itself (docs/design.md ADM-1, QUE-2, listQueueItems): its one
 * filter, whether an item is taken, yes or no, shown from the start; and the queue, whose key the page's
 * path names, so the bar draws nothing for it and every address it builds carries it. It has no search, no
 * orders, no built-in views, no report and no stepping, since the operation takes none of them. It asks the
 * API for a page of the queue's items with the query as the list's reader kept it.
 */
final readonly class QueueItemsList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.queues.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listQueueItems';

    /** The route's parameter of the queue, by its key. */
    public const string QUEUE = 'queueKey';

    /** The address's field of whether an item is taken. */
    public const string TAKEN = 'taken';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which QueuesAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::yesOrNo(self::TAKEN, 'Taken')->shownFromStart(),
                ListFilter::text(self::QUEUE, 'Queue')->setElsewhere(),
            ],
            routeParameters: [self::QUEUE],
        );
    }

    /**
     * A page of the queue's items.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(QueueKey $queue, ListQuery $query): QueueItemList|Refusal
    {
        return $this->api->listQueueItems(
            $queue,
            $query->bool(self::TAKEN),
            $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
