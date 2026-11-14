<?php

declare(strict_types=1);

namespace App\Console\Commands\Plugins;

use App\Services\Integrations\PluginDependents;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\MissingPlugin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh plugins waiting`: each plugin an admin has given a state it works in that the registry hands
 * to nothing, because it does not fit or because its folder is not found at all, with why (docs/design.md
 * INT-12, SEC-25, OPS-6, R220). After an update that is first of all a plugin whose folder changed, which
 * waits for an admin to give it its state again, or one whose folder the update removed. It also names each setting that sends work to a plugin that cannot take it, off, wound down or
 * not fitting, so the work it sends has stopped (INT-15). It changes nothing, so it names nobody, and it
 * exits with a failure while any plugin or setting is waiting, so an update or a monitor can run it.
 *
 *     mh plugins waiting
 */
#[Signature('mh:plugins:waiting')]
#[Description('Show each plugin in use that is handed to nothing, and each setting that names a plugin not in use, and why')]
final class WaitingCommand extends Command
{
    /**
     * List them.
     *
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  PluginDependents  $dependents  The settings that send work to a plugin.
     */
    public function handle(PluginRegistry $registry, PluginDependents $dependents): int
    {
        $waiting = 0;
        foreach ($registry->installed() as $plugin) {
            if ($plugin->unfit === null || ! $plugin->state->isHanded()) {
                continue;
            }
            $waiting++;
            $this->line("{$plugin->name()} ({$plugin->state->value}): {$plugin->unfit}");
        }
        foreach ($registry->missing() as $missing) {
            $waiting++;
            $this->line("{$missing->name} ({$missing->state->value}): ".MissingPlugin::REASON);
        }
        $stranded = $dependents->strandedSettings();
        foreach ($stranded as $setting => $why) {
            $this->line("The setting {$setting}: {$why}");
        }
        if ($waiting === 0 && $stranded === []) {
            $this->line('Every plugin in use fits and is handed out, and every setting that names one names one in use.');

            return self::SUCCESS;
        }
        if ($waiting > 0) {
            $this->error("{$waiting} plugin(s) in use are handed to nothing until an admin acts on the reason given.");
        }
        if ($stranded !== []) {
            $this->error(count($stranded).' setting(s) send their work to a plugin that cannot take it, so that work has stopped.');
        }

        return self::FAILURE;
    }
}
