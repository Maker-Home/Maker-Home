<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\SignInPages\KeyAttemptLimits;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignInLinkLimits;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignInPages\KeyAttemptSettings;
use Illuminate\Support\ServiceProvider;

/**
 * The flows of signing in and of links (docs/design.md API-13, SEC-63, R270): the rules a sign-in page
 * and an operation of a first-party frontend both run, in {@see SignInFlows}, with the counts by target
 * of a link ({@see SignInLinkLimits}) and the numbers a frontend's key is held to ({@see
 * KeyAttemptLimits}).
 *
 * It binds nothing: a flow keeps no state and is made anew wherever it is asked for, as the pages'
 * services are, so a collaborator a test replaces between two requests is the one the next request
 * meets. It declares the settings of the key's numbers.
 */
final class SignInFlowsServiceProvider extends ServiceProvider
{
    /**
     * Declare the settings of the key's numbers, with their checks.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (KeyAttemptSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (KeyAttemptSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }
    }
}
