<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\SettingList as Settings;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of settings as it declares itself (docs/design.md ADM-1, OPS-16, listSettings, readSettingNeighbors):
 * no filter, no search and no order of its own, by name, its page alone in its address. It draws no bar. A
 * setting's page opened from it steps through it, its neighbors read from the server with nothing but the
 * setting's key.
 */
final readonly class SettingList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.settings';

    /** The operation that answers the list. */
    public const string OPERATION = 'listSettings';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a setting's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminSettingsServiceProvider registers.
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
    public function page(ListQuery $query): Settings|Refusal
    {
        return $this->api->listSettings(cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a setting's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The setting's key.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readSettingNeighbors($recordId);
    }
}
