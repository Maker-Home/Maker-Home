<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginWork;
use App\Services\Integrations\GuardedSearchPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Search\SearchSettings;

/**
 * The one search plugin used (docs/design.md ADM-13, INT-13, INT-15): the one the setting names, or, while
 * it names none, the first search plugin in use, in name order. It is asked of the plugin registry by its
 * capability, never by its name, and handed only inside its guard. With none in use, search is not set up:
 * nothing keeps a copy, and a search is answered as unavailable.
 */
final readonly class SearchPlugins
{
    /**
     * @param  PluginRegistry  $registry  The plugins.
     * @param  SettingsReader  $settings  Which search plugin is used.
     */
    public function __construct(
        private PluginRegistry $registry,
        private SettingsReader $settings,
    ) {}

    /**
     * The search plugin used now; null when none is in use, or the one the setting names is not.
     */
    public function used(): ?InstalledPlugin
    {
        $named = trim($this->settings->text(SearchSettings::PLUGIN));
        foreach ($this->registry->ofCapability(Capability::SearchInterface) as $plugin) {
            if ($named === '' || $plugin->id->value === $named) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * The search plugin used, guarded.
     *
     * @return GuardedSearchPlugin|Refusal A refusal with code `unavailable` when none is in use, or the one
     *                                     used could not be made.
     */
    public function plugin(): GuardedSearchPlugin|Refusal
    {
        $plugin = $this->used();
        if ($plugin === null) {
            return new Refusal(RefusalCode::Unavailable, 'Search is not set up yet.', 'No search plugin is in use, or the one the setting searchPlugin names is not.');
        }

        return $this->registry->searchPlugin($plugin);
    }

    /**
     * What is wrong with a value of {@see SearchSettings::PLUGIN} (INT-13, INT-15): it is empty, or the id
     * of a search plugin in use that fits. One that is off, wound down or does not fit takes on no new work,
     * so naming it would stop search with nothing to say so: a plugin is put in use first and named after.
     *
     * @param  string  $value  The setting's value.
     * @return ?string Null when the value may be stored, or is stored and search still works.
     */
    public function settingProblem(string $value): ?string
    {
        $named = trim($value);
        if ($named === '') {
            return null;
        }
        $pluginId = PublicId::fromText($named);
        $plugin = $pluginId instanceof PublicId ? $this->registry->find($pluginId->value) : null;
        if ($plugin === null || $plugin->manifest->capability !== Capability::SearchInterface) {
            return 'No installed search plugin has this id.';
        }
        if (! PluginWork::New->allowedIn($plugin->state)) {
            return "The search plugin {$plugin->name()} is {$plugin->state->value}, so it searches nothing; put it in use first, then name it.";
        }
        if ($plugin->unfit !== null) {
            return "The search plugin {$plugin->name()} does not fit, so it searches nothing: {$plugin->unfit}";
        }

        return null;
    }
}
