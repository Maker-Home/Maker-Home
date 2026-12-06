<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\QueueItemList;
use App\ApiClient\QueueItemSort;
use App\ApiClient\QueueKey;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of a queue's items as it declares itself (docs/design.md ADM-1, QUE-2, listQueueItems): its one
 * filter, the assignee, a person's pill shown from the start that offers Me, Unassigned and the kit's search
 * of the roll; its two orders, the oldest first, which is the API's own, and the newest first; and the queue,
 * whose key the page's path names, so the bar draws nothing for it and every address it builds carries it. It
 * has no search, no built-in views, no report and no stepping, since the operation takes none of them. It
 * asks the API for a page of the queue's items with the query as the list's reader kept it.
 */
final readonly class QueueItemsList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.queues.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listQueueItems';

    /** The route's parameter of the queue, by its key. */
    public const string QUEUE = 'queueKey';

    /** The address's field of the assignee: a person's id, or `none` for nobody. */
    public const string ASSIGNEE = 'assigneeId';

    /** The value of the assignee that keeps the items assigned to nobody. */
    public const string UNASSIGNED = 'none';

    /** The fields of the list's address a form on an item carries back, so the page comes back as it was. */
    public const array KEPT = [self::ASSIGNEE, ListDeclaration::SORT, ListDeclaration::CURSOR];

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
                ListFilter::person(self::ASSIGNEE, 'Assignee')->withMe()->withChoices([self::UNASSIGNED => 'Unassigned'])->shownFromStart(),
                ListFilter::text(self::QUEUE, 'Queue')->setElsewhere(),
            ],
            orders: [
                new ListOrder(QueueItemSort::Since->value, 'Oldest first'),
                new ListOrder(QueueItemSort::MinusSince->value, 'Newest first'),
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
            $query->get(self::ASSIGNEE),
            QueueItemSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
            $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
