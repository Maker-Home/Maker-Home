<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Integrations\PluginDependents;
use App\Services\Search\SearchPlugins;
use App\Support\Search\SearchSettings;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The search part (docs/design.md ADM-13, D212): the registry of what can be searched, which each part
 * that offers a kind adds its source to from its own service provider, the one search plugin used, and the
 * settings of search. The search part names no other part.
 */
final class SearchServiceProvider extends ServiceProvider
{
    /**
     * Bind the registry of sources, one for the process, and the search plugin used.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SearchSources::class);
        $this->app->singleton(SearchPlugins::class);
    }

    /**
     * Declare the settings: the search plugin's id, which names only a search plugin in use that fits, and
     * the limit on one search.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SearchSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(SearchSettings::FIND_SECONDS, SettingChecks::between(1, SearchSettings::MOST_FIND_SECONDS));
        // The setting names only a search plugin in use that fits, so search never stops with nothing saying so (INT-13, INT-15).
        $checks->add(SearchSettings::PLUGIN, fn (string|int|bool|array $value): ?string => is_string($value) ? $this->app->make(SearchPlugins::class)->settingProblem($value) : 'This is a search plugin\'s id, or empty.');
        $this->app->make(PluginDependents::class)->choosingSetting(SearchSettings::PLUGIN, fn (string $value): ?string => $this->app->make(SearchPlugins::class)->settingProblem($value));
    }
}
