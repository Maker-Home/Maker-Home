<?php

declare(strict_types=1);

namespace App\Contracts\Integrations;

use App\Contracts\Capabilities\PluginDetail;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\Capability;
use App\Http\Resources\Plugins\PluginSection;
use App\Services\Integrations\PluginPageSources;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;

/**
 * What the part that owns a capability adds to the page of each plugin of it (docs/design.md INT-6,
 * R575): lines about the plugin, and the capability's own section where it has more to show. The part
 * implements one and adds it to {@see PluginPageSources} under its capability, from its own
 * service provider, so the plugins part names no other part.
 *
 * A source reads what its part already keeps and writes nothing. It is asked only for a caller who holds
 * its permission for the plugin, and its lines never carry a secret.
 */
interface PluginPageSource
{
    /**
     * The capability whose plugins it adds to.
     */
    public function capability(): Capability;

    /**
     * The permissions that show its lines and its section: its own part's, either one answering.
     *
     * @return list<Permission>
     */
    public function permissions(): array;

    /**
     * Its lines about a plugin, in the order to show them.
     *
     * @param  InstalledPlugin  $plugin  A plugin of its capability.
     * @return list<PluginDetail>
     */
    public function listDetails(InstalledPlugin $plugin): array;

    /**
     * The capability's own section of the plugin's page, for this caller; null for a capability that
     * has none.
     *
     * @param  InstalledPlugin  $plugin  A plugin of its capability.
     * @param  Caller  $caller  Who is calling, who holds its permission.
     */
    public function getSection(InstalledPlugin $plugin, Caller $caller): ?PluginSection;
}
