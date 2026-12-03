<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiPool;
use App\ApiClient\ImportRunState;
use App\ApiClient\ImportRunType;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The runs of one import source, as the Import runs section of its plugin's page declares them
 * (docs/design.md ADM-1, MIG-3, listImportRuns, readImportRunNeighbors): the plugin by its id in the page's
 * path, the filter of the record set elsewhere, where a run stands, by the name the page reads
 * (`runState`), sent as the operation's `state`, and its type, by the operation's own name (`type`), since
 * the plugin's page carries no type of its own. Its page is read by the section's own cursor (`runsCursor`),
 * which is no field of this list. A run's page opened from it steps through that plugin's runs as they were
 * filtered; an address that names no plugin asks nothing.
 */
final readonly class PluginImportRunList implements NeighborsRead
{
    /** The named route of the plugin's page, which holds the list. */
    public const string ROUTE = 'admin.plugins.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listImportRuns';

    /** The route's parameter: the plugin's id. */
    public const string PARAMETER = 'pluginId';

    /** The page's name for where a run stands, sent as the operation's `state`. */
    public const string STATE = 'runState';

    /** The page's name for a run's type, the operation's own. */
    public const string TYPE = 'type';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a run's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminPluginsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $states = [];
        foreach (ImportRunState::cases() as $state) {
            $states[$state->value] = IntegrationWords::importState($state);
        }
        $types = [];
        foreach (ImportRunType::cases() as $type) {
            $types[$type->value] = IntegrationWords::importRunType($type);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::record(self::PARAMETER, 'Plugin', null)->setElsewhere(),
                ListFilter::choice(self::STATE, 'Status', $states),
                ListFilter::choice(self::TYPE, 'Type', $types),
            ],
            routeParameters: [self::PARAMETER],
        );
    }

    /**
     * Ask for a run's neighbors among its plugin's runs, the plugin from the list's address.
     *
     * @param  string  $recordId  The run's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it, the plugin among it.
     * @return ?PendingCall<ListNeighbors> Null where the address names no plugin.
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): ?PendingCall
    {
        $pluginId = $query->get(self::PARAMETER);

        return $pluginId === null ? null : $this->pool->readImportRunNeighbors(
            $recordId,
            pluginId: $pluginId,
            state: ImportRunState::tryFrom($query->get(self::STATE) ?? ''),
            type: ImportRunType::tryFrom($query->get(self::TYPE) ?? ''),
        );
    }
}
