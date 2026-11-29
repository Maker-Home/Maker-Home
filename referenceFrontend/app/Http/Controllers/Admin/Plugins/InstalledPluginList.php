<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\PluginState;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of plugins as it declares itself (docs/design.md ADM-1, ADM-4, listPlugins,
 * readPluginNeighbors): what a plugin is used for and its status, the names the page's address reads, with
 * no bar, view, search or order, since the page draws its status as plain choices and the operation takes
 * no order. A plugin's page opened from it steps through it as it was filtered; a plugin whose files are
 * missing has no page and is never a neighbor.
 */
final readonly class InstalledPluginList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.plugins';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPlugins';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a plugin's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminPluginsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $capabilities = [];
        foreach (Capability::cases() as $capability) {
            $capabilities[$capability->value] = IntegrationWords::capability($capability);
        }
        $states = [];
        foreach (PluginState::cases() as $state) {
            $states[$state->value] = IntegrationWords::pluginState($state);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::choice('capability', 'Type', $capabilities),
                ListFilter::choice('state', 'Status', $states),
            ],
        );
    }

    /**
     * Ask for a plugin's neighbors in the list under the same filters.
     *
     * @param  string  $recordId  The plugin's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readPluginNeighbors(
            $recordId,
            capability: Capability::tryFrom($query->get('capability') ?? ''),
            state: PluginState::tryFrom($query->get('state') ?? ''),
        );
    }
}
