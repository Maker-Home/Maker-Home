<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\SettingGroup;
use App\Http\Middleware\FirstPartyOnly;
use App\Services\FirstParty\BrowserSessions;
use App\Services\FirstParty\KeyBrowserLimit;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\FirstParty\FirstPartySettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The first-party step (docs/design.md API-13, API-16, API-17, SEC-54): the door every operation only a
 * first-party frontend may call stands behind ({@see FirstPartyOnly}), the session
 * of the browser such a call is made for ({@see BrowserSessions}) and the
 * number of browsers one key may open ({@see KeyBrowserLimit}), and the frontend a link a call causes
 * lands on ({@see FirstPartyLanding}). Each is made
 * anew where it is asked for, so nothing of one request is kept for the next. This service provider declares the
 * step's one setting, a whole number from 1.
 */
final class FirstPartyServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(BrowserSessions::class);
        $this->app->singleton(KeyBrowserLimit::class);
        $this->app->singleton(FirstPartyLanding::class);
    }

    /**
     * Declare the setting.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (FirstPartySettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
            $checks->add($declaration->name, SettingChecks::atLeast(1));
        }
    }
}
