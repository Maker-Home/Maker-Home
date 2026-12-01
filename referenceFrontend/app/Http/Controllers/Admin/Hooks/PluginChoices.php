<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\PluginList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use App\Support\Admin\PluginPage;
use Illuminate\Container\Attributes\Scoped;

/**
 * The plugins the log of incoming webhooks is filtered by (docs/design.md ADM-1, OPS-13, listPlugins):
 * those with an incoming webhook address, up to the largest page the API gives, asked only of a person
 * who may see plugins. The container keeps one for the request (AdminHooksServiceProvider), so the
 * plugins are read once for the page: the bar's Plugin and the names in the table both come from that
 * one read.
 */
#[Scoped]
final class PluginChoices implements RecordChoices
{
    /** The most plugins read: the largest page the API gives, more than any installation has. */
    private const int PLUGINS = 200;

    /** The plugins as the API answered them for this request; null where they cannot be read. */
    private ?PluginList $plugins = null;

    /** Whether the plugins were read in this request. */
    private bool $read = false;

    /** Whether the plugins were asked for in this request. */
    private bool $asked = false;

    /** @var ?PendingCall<PluginList> The plugins asked; null until they are, or where the person may not list them. */
    private ?PendingCall $pending = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the plugins in the request's pool, once, where the person may list them.
     */
    #[\Override]
    public function ask(): void
    {
        if (! $this->asked) {
            $this->asked = true;
            $this->pending = $this->access->mayCall('listPlugins') ? $this->pool->listPlugins(limit: self::PLUGINS) : null;
        }
    }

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
        if (! $this->read) {
            $this->read = true;
            $this->ask();
            $read = $this->pending?->answer();
            $this->plugins = $read instanceof PluginList ? $read : null;
        }

        return $this->plugins;
    }
}
