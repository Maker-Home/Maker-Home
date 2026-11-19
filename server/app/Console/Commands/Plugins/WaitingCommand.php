<?php

declare(strict_types=1);

namespace App\Console\Commands\Plugins;

use App\Services\Integrations\PluginsWaiting;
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
#[Description('Show each plugin in use that is not being used, and each setting that names a plugin not in use, and why')]
final class WaitingCommand extends Command
{
    /**
     * List them.
     *
     * @param  PluginsWaiting  $waiting  The plugins and settings that wait on an admin.
     */
    public function handle(PluginsWaiting $waiting): int
    {
        $plugins = $waiting->plugins();
        foreach ($plugins as $plugin) {
            $this->line("{$plugin->name} ({$plugin->state->value}): {$plugin->reason}");
        }
        $stranded = $waiting->settings();
        foreach ($stranded as $setting => $why) {
            $this->line("The setting {$setting}: {$why}");
        }
        if ($plugins === [] && $stranded === []) {
            $this->line('Every plugin in use fits and is handed out, and every setting that names one names one in use.');

            return self::SUCCESS;
        }
        if ($plugins !== []) {
            $this->error(count($plugins).' plugin(s) in use are not being used until an admin acts on the reason given.');
        }
        if ($stranded !== []) {
            $this->error(count($stranded).' setting(s) send their work to a plugin that cannot take it, so that work has stopped.');
        }

        return self::FAILURE;
    }
}
