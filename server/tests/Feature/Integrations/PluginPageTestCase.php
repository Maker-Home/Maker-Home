<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use Tests\Support\Integrations\FakePagePlugin;

/**
 * The base of the tests of a plugin's page as data (INT-6): a plugin that describes its page, on, and a
 * person who reaches it.
 */
abstract class PluginPageTestCase extends IntegrationsTestCase
{
    /** The value of the page plugin's signing secret, which nothing it shows may hold. */
    protected const string SECRET = 'page-secret-value';

    /**
     * A plugin that describes its page, on, with its signing secret set.
     *
     * @param  ?\Closure(): list<object>  $sections  The sections it gives; one of every type where null.
     */
    protected function pagePlugin(?\Closure $sections = null): InstalledPlugin
    {
        $name = $this->placePlugin(FakePagePlugin::manifest());
        if ($sections !== null) {
            $this->script->pageSections[$name] = $sections;
        }

        return $this->enable($name, PluginState::InUse, ['signingSecret' => self::SECRET]);
    }

    /**
     * A person who reaches the plugin and holds some permissions.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  list<Permission>  $permissions  What they hold.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function reaching(InstalledPlugin $plugin, array $permissions): array
    {
        [$personId, $as] = $this->person($permissions);
        $this->permissions->authorize($personId, $plugin->id);

        return [$personId, $as];
    }
}
