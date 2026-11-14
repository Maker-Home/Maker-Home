<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SecondFactorStep;
use App\Services\SignInPages\SignInAddressRequests;
use App\Services\SignInPages\SignInPagesReferenceHolder;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\SignInSettings;
use App\Support\SignInPages\Pause;
use App\Support\SignInPages\SignInPagesAddresses;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesQueue;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\ServiceProvider;

/**
 * The sign-in pages (docs/design.md API-13, SEC-16, SEC-20, SEC-32, SEC-59, MEM-21, OPS-31): the
 * server's own pages under `/signIn`, on Laravel's session guard, hasher, validator, limiter and
 * forgery check. Their routes are `routes/signIn/pages.php`.
 *
 * The part binds the people part's {@see SignInAddressConfirmations} for real, in place of the people
 * part's stand-in, since a new sign-in address is confirmed on these pages. The step after the first
 * factor ({@see SecondFactorStep}) is the second factor's pages' to bind. It declares its settings and
 * its notices, and registers its holder of passwords and links for a merge. It sets how long the
 * browser's session at the pages lives from its setting, never less than a sign-in session's greatest
 * age, so a browser signed in there stays signed in, and known, as long as its sign-in session (R93).
 */
final class SignInPagesServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services and the two contracts it provides.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SignInAddressConfirmations::class, SignInAddressRequests::class);
        $this->app->singleton(SignInPagesAddresses::class, static fn (): SignInPagesAddresses => new SignInPagesAddresses((string) config('app.url')));
        $this->app->singleton(SignInPagesQueue::class);
        $this->app->singleton(Pause::class);
    }

    /**
     * Declare the settings and the notices, and register the holder for a merge.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SignInPagesSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (SignInPagesSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (SignInPagesNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SignInPagesReferenceHolder::class));

        $this->callAfterResolving('session', function (): void {
            $settings = $this->app->make(SettingsReader::class);
            $seconds = max($settings->integer(SignInPagesSettings::SIGN_IN_PAGES_SESSION_SECONDS), $settings->integer(SignInSettings::GREATEST_AGE_SECONDS));
            config(['session.lifetime' => intdiv($seconds + 59, 60)]);
        });
    }
}
