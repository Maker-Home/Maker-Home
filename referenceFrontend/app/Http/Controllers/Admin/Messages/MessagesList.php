<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Messages;

use App\ApiClient\ApiPool;
use App\ApiClient\MessageRecordList;
use App\ApiClient\MessageSource;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\People\PersonMessagesList;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\MessageWords;

/**
 * The list of every message sent to a person, as it declares itself (docs/design.md ADM-1, MSG-8, listMessages):
 * a search of the recipient's name; Source, Channel and Status shown from the start, each also offering the
 * several values a built-in view sets at once; When, a span of days sent as moments or a preset; and Person, a
 * pill. Its built-in views are Not delivered, From admins and Class messages. It has no orders, no report and
 * so no saved views, and no stepping, since a message opens in a window. It asks the API for a page of the list
 * with the query as the list's reader kept it. The person's Messages card is the same list kept to the person
 * ({@see PersonMessagesList}), which takes its filters and views from here.
 */
final readonly class MessagesList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.messages.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listMessages';

    /** The address's field of the sources. */
    public const string SOURCE = 'source';

    /** The address's field of the channels. */
    public const string CHANNEL = 'channel';

    /** The address's field of the statuses. */
    public const string STATE = 'state';

    /** The address's field of the first day of When. */
    public const string FROM = 'createdFrom';

    /** The address's field of the day When ends before. */
    public const string BEFORE = 'createdBefore';

    /** The address's field of When's preset. */
    public const string PRESET = 'createdPreset';

    /** The address's field of the one person. */
    public const string PERSON = 'personId';

    /** How many messages a page of the list shows. */
    private const int PAGE_SIZE = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, in which a day of When begins.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration, which AdminMessagesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            search: ListFilter::text('search', 'Recipient'),
            filters: [...self::filters(), ListFilter::person(self::PERSON, 'Person')],
            views: self::views(),
        );
    }

    /**
     * The filters both lists of messages share: Source, Channel and Status shown from the start, then When.
     *
     * @return list<ListFilter>
     */
    public static function filters(): array
    {
        return [
            ListFilter::choice(self::SOURCE, 'Source', MessageWords::sources())->shownFromStart(),
            ListFilter::choice(self::CHANNEL, 'Channel', MessageWords::channels())->shownFromStart(),
            ListFilter::choice(self::STATE, 'Status', MessageWords::states())->shownFromStart(),
            ListFilter::days(self::FROM, self::BEFORE, 'When')->asMoments()->withPreset(self::PRESET)->shownFromStart(),
        ];
    }

    /**
     * The built-in views both lists of messages share.
     *
     * @return list<BuiltInView>
     */
    public static function views(): array
    {
        return [
            new BuiltInView('Not delivered', [self::STATE => MessageWords::NOT_DELIVERED]),
            new BuiltInView('From admins', [self::SOURCE => MessageSource::Admin->value]),
            new BuiltInView('Class messages', [self::SOURCE => MessageWords::CLASS_MESSAGES]),
        ];
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): MessageRecordList|Refusal
    {
        $zone = $this->time->zone();

        return $this->pool->listMessages(
            source: $query->get(self::SOURCE),
            channel: $query->get(self::CHANNEL),
            state: $query->get(self::STATE),
            createdFrom: $query->moment(self::FROM, $zone),
            createdBefore: $query->moment(self::BEFORE, $zone),
            createdPreset: $query->preset(self::PRESET)?->value,
            personId: $query->get(self::PERSON),
            search: $query->get('search'),
            cursor: $query->get(ListDeclaration::CURSOR),
            limit: self::PAGE_SIZE,
            returnTotalSize: true,
        )->answer();
    }
}
