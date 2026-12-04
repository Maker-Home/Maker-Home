<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\MessageRecordList;
use App\ApiClient\PendingCall;
use App\Http\Controllers\Admin\Messages\MessagesList;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The messages to one person, as the list on the Messages card of their page declares itself (docs/design.md
 * ADM-1, ADM-2, MSG-8, listPersonMessages): the list Messages kept to the person, by their id in the page's
 * path, the filter of the record set elsewhere; then Source, Channel and Status shown from the start, and When,
 * a span of days sent as moments or a preset; and the three built-in views of Messages. It has no search, no
 * orders, no report and so no saved views, and no stepping, since a message opens in a window. It asks the
 * API for a page of the list with the query as the list's reader kept it.
 */
final readonly class PersonMessagesList
{
    /** The named route of the person's page, which holds the list. */
    public const string ROUTE = 'admin.people.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPersonMessages';

    /** The route's parameter: the person's id. */
    public const string PARAMETER = 'personId';

    /** How many messages a page of the card shows. */
    public const int PAGE_SIZE = 10;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, in which a day of When begins.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration, which PeopleAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::record(self::PARAMETER, 'Person', null)->setElsewhere(),
                ...MessagesList::filters(),
            ],
            views: MessagesList::views(),
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * A page of the list, added to the request's pool.
     *
     * @param  ListQuery  $query  The list's query, the person and its page included.
     * @return PendingCall<MessageRecordList>
     */
    public function ask(ListQuery $query): PendingCall
    {
        $zone = $this->time->zone();

        return $this->pool->listPersonMessages(
            (string) $query->get(self::PARAMETER),
            source: $query->get(MessagesList::SOURCE),
            channel: $query->get(MessagesList::CHANNEL),
            state: $query->get(MessagesList::STATE),
            createdFrom: $query->moment(MessagesList::FROM, $zone),
            createdBefore: $query->moment(MessagesList::BEFORE, $zone),
            createdPreset: $query->preset(MessagesList::PRESET)?->value,
            cursor: $query->get(ListDeclaration::CURSOR),
            limit: self::PAGE_SIZE,
            returnTotalSize: true,
        );
    }
}
