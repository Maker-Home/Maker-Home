<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationBlockList;
use App\ApiClient\RegistrationBlockStatus;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\NoShowWords;

/**
 * The list of blocks from registering for missed classes as it declares itself (docs/design.md ADM-1,
 * EVT-21, listRegistrationBlocks): its one filter, the status, shown from the start with
 * `events.registrationBlock.view`, and the built-in views Waiting and Active. It has no search, no orders,
 * no report and no stepping, since the API has none of them for blocks. It asks the API for a page of the
 * list with the query as the list's reader kept it.
 */
final readonly class BlockList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.noShows.index';

    /** The address's field of the status. */
    public const string STATUS = 'status';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which NoShowsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listRegistrationBlocks',
            filters: [
                ListFilter::choice(self::STATUS, 'Status', NoShowWords::statuses(), PermissionKey::EventsRegistrationBlockView)->shownFromStart(),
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
        return $this->api->listRegistrationBlocks(
            status: $query->get(self::STATUS),
            cursor: $query->get(ListDeclaration::CURSOR),
        );
    }
}
