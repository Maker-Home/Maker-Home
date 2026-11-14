<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginWork;
use App\Services\Integrations\PluginRegistry;
use App\Support\Files\FilesSettings;
use App\Support\PublicId;

/**
 * What the setting that names the storage plugin new files are kept at may hold (docs/design.md INT-13,
 * INT-15, R213, R220): empty, or the id of a storage plugin in use that fits. One that is off, wound
 * down, waiting for an update, or no storage plugin at all takes on no new file, so naming it would
 * answer every upload as unavailable with nothing else to say so: a plugin is put in use first and
 * named after. The same answer is the save's check and the line `mh plugins waiting` prints for a value
 * already stored.
 */
final readonly class StoragePluginSetting
{
    /**
     * @param  PluginRegistry  $registry  The plugins.
     */
    public function __construct(
        private PluginRegistry $registry,
    ) {}

    /**
     * What is wrong with a value of {@see FilesSettings::PLUGIN}.
     *
     * @param  string  $value  The setting's value.
     * @return ?string Null when the value may be stored, or is stored and new files are still kept.
     */
    public function problem(string $value): ?string
    {
        $named = trim($value);
        if ($named === '') {
            return null;
        }
        $pluginId = PublicId::fromText($named);
        $plugin = $pluginId instanceof PublicId ? $this->registry->find($pluginId->value) : null;
        if ($plugin === null || $plugin->manifest->capability !== Capability::StorageInterface) {
            return 'No installed storage plugin has this id.';
        }
        if (! PluginWork::New->allowedIn($plugin->state)) {
            return "The storage plugin {$plugin->name()} is {$plugin->state->value}, so it keeps no new file; put it in use first, then name it.";
        }
        if ($plugin->unfit !== null) {
            return "The storage plugin {$plugin->name()} does not fit, so it keeps no new file: {$plugin->unfit}";
        }

        return null;
    }
}
