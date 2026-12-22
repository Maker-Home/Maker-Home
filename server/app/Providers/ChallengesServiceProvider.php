<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\SettingGroup;
use App\Services\Challenges\Challenges;
use App\Services\Integrations\PluginDependents;
use App\Support\Challenges\ChallengeSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\SettingDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * The challenges part (docs/design.md SEC-15): the one way the core asks a challenge on a public form
 * ({@see Challenges}), for a checkout and a step of signing in alike, and its setting, the challenge plugin
 * it asks through, which is not switched off while the setting names it
 * ({@see PluginDependents::namedBySetting()}) and is checked as it is saved.
 */
final class ChallengesServiceProvider extends ServiceProvider
{
    /**
     * Bind the challenges, which keep nothing.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(Challenges::class);
    }

    /**
     * Declare the setting and the challenge plugin's dependent.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ChallengeSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
        }

        $dependents = $this->app->make(PluginDependents::class);
        // The public forms' challenge is asked through the plugin the setting names, or the one in use (INT-15, R213).
        $dependents->namedBySetting(
            ChallengeSettings::PLUGIN,
            static fn (InstalledPlugin $plugin): bool => Challenges::serves($plugin),
            'that the challenge on public sign-in and checkout forms is asked through',
        );
        $dependents->choosingSetting(ChallengeSettings::PLUGIN, PluginDependents::ofText(fn (string $value): ?string => $this->app->make(Challenges::class)->settingProblem($value)));
    }
}
