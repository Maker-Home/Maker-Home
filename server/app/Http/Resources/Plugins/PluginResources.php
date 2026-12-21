<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PluginState;
use App\Http\Resources\Messages\DestinationsSection;
use App\Services\Integrations\ChoiceMapEntryLists;
use App\Services\Integrations\PluginConnections;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginPageSources;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginSettingValues;
use App\Support\Api\Caller;
use App\Support\Integrations\IncomingWebhookUrls;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\MissingPlugin;
use App\Support\Refusal;

/**
 * Makes the answer for installed plugins (docs/design.md INT-2, INT-6, INT-9, R575, SEC-6): each plugin's
 * page as one caller may be shown it. The problems with its settings the plugin reports, first, the
 * settings section, the lines the plugin says of itself, and a message transport's section of the destinations a post may go to, which the page reads
 * by their own operation, are shown to a caller who may view plugins; what the part that owns its capability adds ({@see PluginPageSources})
 * is shown to a caller who holds that part's permission. A plugin of which the caller may be shown no
 * section has no page for that caller, and is left out of a list.
 *
 * The operation's own permission has let the caller reach the plugin, or every plugin for a list; each
 * section's permission is one no relationship gives, so whether the caller holds it is asked once, as an
 * operation's is. A list gives no lines, which would make every plugin listed.
 */
final readonly class PluginResources
{
    /**
     * @param  PluginSettingValues  $settings  The settings as an admin may see them.
     * @param  IncomingWebhookUrls  $addresses  Each plugin's address for incoming calls.
     * @param  PluginFaults  $faults  The recent faults.
     * @param  PluginPageSources  $sources  What each capability's part adds.
     * @param  PluginRegistry  $registry  What a plugin says of itself.
     * @param  Authorizer  $permissions  Which sections the caller may be shown.
     * @param  ChoiceMapEntryLists  $entryLists  The core's lists a map of picks is keyed by (INT-17).
     * @param  PluginConnections  $connections  Whether a plugin connected by OAuth holds its tokens (INT-17).
     */
    public function __construct(
        private PluginSettingValues $settings,
        private IncomingWebhookUrls $addresses,
        private PluginFaults $faults,
        private PluginPageSources $sources,
        private PluginRegistry $registry,
        private Authorizer $permissions,
        private ChoiceMapEntryLists $entryLists,
        private PluginConnections $connections,
    ) {}

    /**
     * A plugin's page, as the caller may be shown it.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which the caller reached.
     * @param  Caller  $caller  Who is calling.
     * @return ?Plugin Null where the caller may be shown no section of it.
     */
    public function one(InstalledPlugin $plugin, Caller $caller): ?Plugin
    {
        $source = $this->sources->sourceOf($plugin->manifest->capability);
        $seesSettings = $this->permissions->checkOperation($caller, Permission::SystemPluginSettingView) === true;
        $seesSource = $source !== null && $this->permissions->checkOperation($caller, ...$source->permissions()) === true;
        if (! $seesSettings && ! $seesSource) {
            return null;
        }
        $sections = [];
        if ($seesSettings) {
            $problems = $this->registry->ownProblems($plugin);
            if (! $problems instanceof Refusal && $problems !== []) {
                $sections[] = PluginSection::ofProblems(new PluginProblems(array_map(PluginProblemLine::of(...), $problems)));
            }
            $sections[] = $this->settingsSection($plugin, $this->faults->recentCounts());
        }
        $facts = $seesSource ? $source->listDetails($plugin) : [];
        if ($seesSettings) {
            $own = $this->registry->getOwnDetails($plugin);
            $facts = [...$facts, ...($own instanceof Refusal ? [] : $own)];
        }
        if ($facts !== []) {
            $sections[] = PluginSection::ofFacts(new PluginDetails(array_map(PluginDetailLine::of(...), $facts)));
        }
        if ($seesSettings && self::listsDestinations($plugin)) {
            $sections[] = PluginSection::ofDestinations(new DestinationsSection($plugin->id));
        }
        $section = $seesSource ? $source->getSection($plugin, $caller) : null;
        if ($section !== null) {
            $sections[] = $section;
        }

        return new Plugin($plugin->id, $plugin->name(), $plugin->manifest->capability?->listed(), $sections, false);
    }

    /**
     * The plugins of which the caller may be shown something, each as the caller may be shown it in a
     * list, in the order given. With `$settingsOnly`, only those whose settings the caller may see, as a
     * list filtered by a plugin's state is, since the state is a part of the settings.
     *
     * A plugin whose files are missing is given only to a caller who may see plugins' settings, since its
     * state is all it has: its id and its recorded name, marked, with no section.
     *
     * @param  list<InstalledPlugin|MissingPlugin>  $plugins  The plugins.
     * @param  Caller  $caller  Who is calling.
     * @param  bool  $settingsOnly  Whether a plugin whose settings the caller may not see is left out.
     * @return list<Plugin>
     */
    public function many(array $plugins, Caller $caller, bool $settingsOnly = false): array
    {
        $seesSettings = $this->permissions->checkOperation($caller, Permission::SystemPluginSettingView) === true;
        $counts = $seesSettings ? $this->faults->recentCounts() : [];
        /** @var array<string, bool> $held Whether the caller holds each source's permission, by its key. */
        $held = [];
        $answers = [];
        foreach ($plugins as $plugin) {
            if ($plugin instanceof MissingPlugin) {
                if ($seesSettings) {
                    $answers[] = new Plugin($plugin->id, $plugin->name, null, [], true);
                }

                continue;
            }
            $source = $this->sources->sourceOf($plugin->manifest->capability);
            $seesSource = false;
            if ($source !== null) {
                $key = $source->permissions()[0]->value;
                $held[$key] ??= $this->permissions->checkOperation($caller, ...$source->permissions()) === true;
                $seesSource = $held[$key];
            }
            if (! $seesSettings && ($settingsOnly || ! $seesSource)) {
                continue;
            }
            $sections = $seesSettings ? [$this->settingsSection($plugin, $counts)] : [];
            $section = $seesSource ? $source->getSection($plugin, $caller) : null;
            if ($section !== null) {
                $sections[] = $section;
            }
            $answers[] = new Plugin($plugin->id, $plugin->name(), $plugin->manifest->capability?->listed(), $sections, false);
        }

        return $answers;
    }

    /**
     * A plugin as an admin just changed it, for a caller {@see self::one()} shows nothing: its settings
     * section alone, which is what was changed.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function changed(InstalledPlugin $plugin): Plugin
    {
        return new Plugin($plugin->id, $plugin->name(), $plugin->manifest->capability?->listed(), [$this->settingsSection($plugin, $this->faults->recentCounts())], false);
    }

    /**
     * Whether a plugin's page lists the destinations a post may go to: it is a message transport that is on
     * and declares it posts to destinations (MSG-12).
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private static function listsDestinations(InstalledPlugin $plugin): bool
    {
        return $plugin->state === PluginState::InUse
            && $plugin->manifest->capability === Capability::MessageTransportInterface
            && $plugin->can(MessageTransportAbility::PostsToDestinations);
    }

    /**
     * The settings section of a plugin.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  array<int, int>  $counts  The recent faults, by plugin record.
     */
    private function settingsSection(InstalledPlugin $plugin, array $counts): PluginSection
    {
        $entryNames = [];
        foreach ($plugin->manifest->settings as $setting) {
            if ($setting->entries !== null) {
                $entryNames[$setting->key] = $this->entryLists->entries($setting->entries);
            }
        }

        return PluginSection::ofSettings(PluginSettings::of($plugin, $this->settings->views($plugin), $this->addresses->of($plugin), $counts[$plugin->recordId ?? 0] ?? 0, $entryNames, $this->connections->connected($plugin)));
    }
}
