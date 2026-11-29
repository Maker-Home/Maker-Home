<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementList as Page;
use App\ApiClient\AnnouncementStatus;
use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of announcements as it declares itself (docs/design.md ADM-1, MSG-12, listAnnouncements): its
 * one filter, the status, shown from the start, and drawn disabled for a person without
 * `messages.broadcast.view`, which `listAnnouncements` also asks of any status but the current one and no
 * operation asks as its own. It has no search, no orders, no report and no stepping, since the API has none of them for
 * announcements. It asks the API for a page of the list with the query as the list's reader kept it, in the
 * server's order, the newest start first.
 */
final readonly class AnnouncementList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.announcements.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listAnnouncements';

    /** The address's field of the status. */
    public const string STATUS = 'status';

    /** How many announcements a page of the list shows. */
    private const int PAGE_SIZE = 50;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminAnnouncementsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(self::STATUS, 'Status', AnnouncementWords::STATUSES, PermissionKey::MessagesBroadcastView)->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Page|Refusal
    {
        $status = $query->get(self::STATUS);

        return $this->api->listAnnouncements(
            status: $status === null ? null : AnnouncementStatus::tryFrom($status),
            cursor: $query->get(ListDeclaration::CURSOR),
            limit: self::PAGE_SIZE,
            returnTotalSize: true,
        );
    }
}
