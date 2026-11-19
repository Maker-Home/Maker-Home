<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\PluginList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use App\Support\Admin\PluginPage;

/**
 * The plugins the log of incoming webhooks is filtered by (docs/design.md ADM-1, OPS-13, listPlugins):
 * those with an incoming webhook address, up to the largest page the API gives, asked only of a person
 * who may see plugins. The container keeps one for the request (AdminHooksServiceProvider), so the
 * plugins are read once for the page: the bar's Plugin and the names in the table both come from that
 * one read.
 */
final class PluginChoices implements RecordChoices
{
    /** The most plugins read: the largest page the API gives, more than any installation has. */
    private const int PLUGINS = 200;

    /** The plugins as the API answered them for this request; null where they cannot be read. */
    private ?PluginList $plugins = null;

    /** Whether the plugins were asked for in this request. */
    private bool $asked = false;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * The plugins that receive incoming webhooks, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see plugins, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $plugins = $this->plugins();
        if ($plugins === null) {
            return null;
        }
        $choices = [];
        foreach ($plugins->items as $plugin) {
            if (PluginPage::settings($plugin)?->incomingWebhookAddress !== null) {
                $choices[$plugin->id] = $plugin->name;
            }
        }

        return $choices;
    }

    /**
     * The name of every plugin the person may see, by its id, for the rows of the log.
     *
     * @return array<string, string> None where the person may not see plugins, or the API refused.
     */
    public function names(): array
    {
        $names = [];
        foreach ($this->plugins()->items ?? [] as $plugin) {
            $names[$plugin->id] = $plugin->name;
        }

        return $names;
    }

    /**
     * The plugins, read once for the request.
     */
    private function plugins(): ?PluginList
    {
        if (! $this->asked) {
            $this->asked = true;
            $read = $this->access->holds(PermissionKey::SystemPluginView) ? $this->api->listPlugins(limit: self::PLUGINS) : null;
            $this->plugins = $read instanceof PluginList ? $read : null;
        }

        return $this->plugins;
    }
}
