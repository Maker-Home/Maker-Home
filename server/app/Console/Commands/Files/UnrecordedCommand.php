<?php

declare(strict_types=1);

namespace App\Console\Commands\Files;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\StorageAbility;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginRegistry;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh files unrecorded`: each object a storage plugin holds that no stored file's record names
 * (docs/design.md SEC-17), which only a process killed between a file's put and the commit of its change
 * leaves, or a database restored from before files were kept. Each plugin that lists what it holds is
 * compared with the records; one that does not list is named as not compared. A file being kept at that
 * moment, whose change has not committed, is named too, so a name is looked at again before anything is
 * done about it. It changes nothing, so it
 * names nobody, and it exits with a failure while any object is unrecorded or any plugin could not be
 * compared, so a monitor can run it. What to do with an object it names is an admin's decision.
 *
 *     mh files unrecorded
 */
#[Signature('mh:files:unrecorded')]
#[Description('Show each object a storage plugin holds that no stored file records')]
final class UnrecordedCommand extends Command
{
    /** The most locations printed for one plugin. */
    private const int SHOWN = 50;

    /**
     * Compare them.
     *
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  StoredFiles  $files  Compares a plugin with the records.
     */
    public function handle(PluginRegistry $registry, StoredFiles $files): int
    {
        $found = 0;
        $uncompared = 0;
        foreach ($registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::StorageInterface || $plugin->recordId === null || $plugin->state !== PluginState::InUse) {
                continue;
            }
            if (! $plugin->can(StorageAbility::Lists)) {
                $uncompared++;
                $this->line("{$plugin->name()}: it does not list what it holds, so it is not compared.");

                continue;
            }
            $unrecorded = $files->unrecorded($plugin);
            if ($unrecorded instanceof Refusal) {
                $uncompared++;
                $this->line("{$plugin->name()}: {$unrecorded->message}");

                continue;
            }
            $found += count($unrecorded);
            $this->line("{$plugin->name()}: ".count($unrecorded).' object(s) no record names.');
            foreach (array_slice($unrecorded, 0, self::SHOWN) as $location) {
                $this->line("  {$location}");
            }
            if (count($unrecorded) > self::SHOWN) {
                $this->line('  and '.(count($unrecorded) - self::SHOWN).' more.');
            }
        }
        if ($found === 0 && $uncompared === 0) {
            $this->line('Every object each storage plugin holds is named by a record.');

            return self::SUCCESS;
        }
        if ($found > 0) {
            $this->error("{$found} object(s) are held that no record names: no operation reaches them.");
        }
        if ($uncompared > 0) {
            $this->error("{$uncompared} storage plugin(s) could not be compared.");
        }

        return self::FAILURE;
    }
}
