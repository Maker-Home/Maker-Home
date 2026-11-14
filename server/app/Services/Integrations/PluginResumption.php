<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Support\Integrations\InstalledPlugin;

/**
 * What each part does when an admin gives a plugin a state it is handed in (docs/design.md INT-15,
 * OPS-13): work that waited for it while it could not be handed out goes on. The incoming webhooks part
 * adds the pushing of the jobs for its waiting calls, in its own service provider. Each step runs inside
 * the admin's change, so what it pushes commits with it.
 */
final class PluginResumption
{
    /** @var list<\Closure(InstalledPlugin): void> The steps. */
    private array $steps = [];

    /**
     * Add a step.
     *
     * @param  \Closure(InstalledPlugin): void  $step  What a part does for the plugin, as it now is.
     */
    public function add(\Closure $step): void
    {
        $this->steps[] = $step;
    }

    /**
     * Take every step for a plugin that is handed out again.
     *
     * @param  InstalledPlugin  $plugin  The plugin, as it now is.
     */
    public function resume(InstalledPlugin $plugin): void
    {
        foreach ($this->steps as $step) {
            $step($plugin);
        }
    }
}
