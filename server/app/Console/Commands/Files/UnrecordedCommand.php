<?php

declare(strict_types=1);

namespace App\Console\Commands\Files;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\StorageProviderAbility;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh files unrecorded`: each object a storage provider holds that no stored file's record names
 * (docs/design.md SEC-17), which only a process killed between a file's put and the commit of its change
 * leaves, or a database restored from before files were kept. Each provider that lists what it holds is
 * compared with the records; one that does not list is named as not compared. A file being kept at that
 * moment, whose change has not committed, is named too, so a name is looked at again before anything is
 * done about it. It changes nothing, so it
 * names nobody, and it exits with a failure while any object is unrecorded or any provider could not be
 * compared, so a monitor can run it. What to do with an object it names is an admin's decision.
 *
 *     mh files unrecorded
 */
#[Signature('mh:files:unrecorded')]
#[Description('Show each object a storage provider holds that no stored file records')]
final class UnrecordedCommand extends Command
{
    /** The most locations printed for one provider. */
    private const int SHOWN = 50;

    /**
     * Compare them.
     *
     * @param  ProviderRegistry  $registry  The installed providers.
     * @param  StoredFiles  $files  Compares a provider with the records.
     */
    public function handle(ProviderRegistry $registry, StoredFiles $files): int
    {
        $found = 0;
        $uncompared = 0;
        foreach ($registry->installed() as $provider) {
            if ($provider->manifest->capability !== Capability::StorageProvider || $provider->recordId === null || ! $provider->state->isHanded()) {
                continue;
            }
            if (! $provider->can(StorageProviderAbility::Lists)) {
                $uncompared++;
                $this->line("{$provider->name()}: it does not list what it holds, so it is not compared.");

                continue;
            }
            $unrecorded = $files->unrecorded($provider);
            if ($unrecorded instanceof Refusal) {
                $uncompared++;
                $this->line("{$provider->name()}: {$unrecorded->message}");

                continue;
            }
            $found += count($unrecorded);
            $this->line("{$provider->name()}: ".count($unrecorded).' object(s) no record names.');
            foreach (array_slice($unrecorded, 0, self::SHOWN) as $location) {
                $this->line("  {$location}");
            }
            if (count($unrecorded) > self::SHOWN) {
                $this->line('  and '.(count($unrecorded) - self::SHOWN).' more.');
            }
        }
        if ($found === 0 && $uncompared === 0) {
            $this->line('Every object each storage provider holds is named by a record.');

            return self::SUCCESS;
        }
        if ($found > 0) {
            $this->error("{$found} object(s) are held that no record names: no operation reaches them.");
        }
        if ($uncompared > 0) {
            $this->error("{$uncompared} storage provider(s) could not be compared.");
        }

        return self::FAILURE;
    }
}
