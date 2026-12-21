<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\NotificationGroup;
use App\ApiClient\NotificationList as Notifications;
use App\ApiClient\PendingCall;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;
use App\Support\Admin\NotificationGroupSwitch;
use App\Support\Portal\NoticeWords;
use Illuminate\Http\Request;

/**
 * The catalogue of notifications as it declares itself (docs/design.md ADM-1, NTF-1, listNotifications,
 * readNotificationNeighbors): the search over a notification's key and subject, the filters Group, in the
 * order the Groups card draws them, and Status, On, Off or Always on, each shown from the start, the built-in
 * views On and Off, and no order of its own, by key. A notification's page opened from it steps through it,
 * its neighbors read from the server with the same search and filters.
 */
final readonly class NotificationList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.notifications';

    /** The operation that answers the list. */
    public const string OPERATION = 'listNotifications';

    /** The address's field of the search. */
    public const string SEARCH = 'search';

    /** The address's field of the group. */
    public const string GROUP = 'group';

    /** The address's field of the status. */
    public const string STATUS = 'status';

    /** Each status the list is filtered by, by the value the operation takes, and what it says. */
    public const array STATUSES = ['on' => NotificationGroupSwitch::ON, 'off' => NotificationGroupSwitch::OFF, 'always' => NotificationGroupSwitch::ALWAYS_ON];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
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
            search: ListFilter::text(self::SEARCH, 'Search'),
            filters: [
                ListFilter::choice(self::GROUP, 'Group', array_combine(
                    array_map(static fn (NotificationGroup $group): string => $group->value, NotificationGroupSwitch::ORDER),
                    array_map(NoticeWords::groupTitle(...), NotificationGroupSwitch::ORDER),
                ))->shownFromStart(),
                ListFilter::choice(self::STATUS, 'Status', self::STATUSES)->shownFromStart(),
            ],
            views: [
                new BuiltInView(NotificationGroupSwitch::ON, [self::STATUS => 'on']),
                new BuiltInView(NotificationGroupSwitch::OFF, [self::STATUS => 'off']),
            ],
        );
    }

    /**
     * The list's search, filters and page a form of the catalogue sent back, each field the list reads that the
     * form holds as text, so an act sent in place redraws the list as it was.
     *
     * @param  Request  $request  The form.
     * @return array<string, string>
     */
    public static function keptOf(Request $request): array
    {
        $kept = [];
        foreach (self::declaration()->fields() as $field) {
            $value = $request->input($field);
            if (is_string($value) && $value !== '') {
                $kept[$field] = $value;
            }
        }

        return $kept;
    }

    /**
     * Ask for a page of the list, sent with the request's other reads.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     * @return PendingCall<Notifications>
     */
    public function ask(ListQuery $query): PendingCall
    {
        return $this->pool->listNotifications(
            search: $query->get(self::SEARCH),
            group: self::groupOf($query),
            status: $query->get(self::STATUS),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }

    /**
     * Ask for a notification's neighbors in the list, with the same search and filters and no page.
     *
     * @param  string  $recordId  The notification's key.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readNotificationNeighbors($recordId, search: $query->get(self::SEARCH), group: self::groupOf($query), status: $query->get(self::STATUS));
    }

    /**
     * The group the query holds; null for every group.
     *
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     */
    private static function groupOf(ListQuery $query): ?NotificationGroup
    {
        $group = $query->get(self::GROUP);

        return $group === null ? null : NotificationGroup::tryFrom($group);
    }
}
