<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\NotificationList as Notifications;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The catalogue of notifications as it declares itself (docs/design.md ADM-1, NTF-1, listNotifications,
 * readNotificationNeighbors): no filter, no search and no order of its own, by key, its page alone in its
 * address. It draws no bar. A notification's page opened from it steps through it, its neighbors read from the
 * server with nothing but the notification's key.
 */
final readonly class NotificationList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.notifications';

    /** The operation that answers the list. */
    public const string OPERATION = 'listNotifications';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a notification's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminNotificationsServiceProvider registers.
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
    public function page(ListQuery $query): Notifications|Refusal
    {
        return $this->api->listNotifications(cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a notification's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The notification's key.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readNotificationNeighbors($recordId);
    }
}
