<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Enums\SettingGroup;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Models\SecondFactor\PasskeyOwner;
use App\Models\SecondFactor\RecoveryCode;
use App\Services\Audit\AuditRecordNames;
use App\Services\Notifications\NoticeValues;
use App\Services\SecondFactor\AuthenticatorSecrets;
use App\Services\SecondFactor\PasskeyCeremonies;
use App\Services\SecondFactor\PasskeyPathResolver;
use App\Services\SecondFactor\PasskeySignIns;
use App\Services\SecondFactor\ResetToSystemAdmins;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorReferenceHolder;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\People\PersonReferenceHolders;
use App\Support\SecondFactor\PasskeyOrigin;
use App\Support\SecondFactor\SecondFactorSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as AuthenticatorCodes;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use Laravel\Passkeys\Passkeys;
use PragmaRX\Google2FA\Google2FA;

/**
 * The second factor part (docs/design.md SEC-2, SEC-21, SEC-61, NTF-9, D117, D118, D170): authenticator
 * apps, passkeys and security keys, recovery codes, the checks the sign-in pages call, a reset of a lost
 * factor, and whether a role's powers are live.
 *
 * Fortify and the passkeys library are used as libraries and nothing more: their own service providers
 * are not loaded (the server's composer file leaves them out of discovery) and their routes are switched
 * off besides, so neither adds a route, a page, a command or a migration. From Fortify the part takes the
 * checker of an app's codes, given no cache: Fortify's own guard against a code used twice keeps the code
 * alone, so it would refuse a second person whose app shows the same six digits, and the part's own claim,
 * by secret and code, is the one guard ({@see SecondFactorService}). From the passkeys library the part
 * takes its actions, set to read and write this part's own models, and its option makers under the part's
 * own options. The address a passkey is made and checked for is the request's, read at each call
 * ({@see PasskeyOrigin}): a first-party frontend's where the first-party step kept one, else the server's
 * own. The library's shared configuration is given no address at all, so a library call that would read
 * one from there fails rather than check for the wrong address.
 *
 * The part binds {@see RolePowers} and {@see SecondFactorStates}, and nothing else does: neither has a
 * stand-in, so without this service provider the container cannot make the sign-in pages, the permission function
 * or anything else that asks whether a person has a second factor, and nobody is ever answered as having
 * none because the part is missing. It declares its setting and the notice of a reset to every system admin (the
 * notice to the person, on every channel they have, is declared with the other security notices), and
 * registers its holder for a merge and the apps' secrets for encrypting again under a new key.
 */
final class SecondFactorServiceProvider extends ServiceProvider
{
    /**
     * Set the two libraries up and bind the part's contracts.
     */
    #[\Override]
    public function register(): void
    {
        Fortify::ignoreRoutes();
        Passkeys::ignoreRoutes();
        Passkeys::useUserModel(PasskeyOwner::class);
        Passkeys::usePasskeyModel(Passkey::class);

        $this->app->singleton(AuthenticatorCodes::class, static fn (): TwoFactorAuthenticationProvider => new TwoFactorAuthenticationProvider(new Google2FA));
        $this->app->singleton(PasskeyOrigin::class, fn (): PasskeyOrigin => new PasskeyOrigin(
            fn (): Request => $this->app->make('request'),
            static fn (): string => (string) config('app.url'),
        ));
        $this->app->singleton(WrongAnswers::class);
        $this->app->singleton(PasskeyCeremonies::class);
        $this->app->singleton(PasskeySignIns::class);
        $this->app->singleton(SecondFactorService::class);
        $this->app->singleton(SecondFactorStates::class, SecondFactorService::class);
        $this->app->singleton(SecondFactorCheckService::class);
        $this->app->singleton(SecondFactorChecks::class, SecondFactorCheckService::class);
        $this->app->singleton(RolePowers::class, SessionRolePowers::class);
        $this->app->singleton(AuthenticatorSecrets::class);
        $this->app->singleton(PasskeyPathResolver::class);
        $this->app->singleton(ResetToSystemAdmins::class);
        $this->app->singleton(SecondFactorReferenceHolder::class);
        $this->app->singleton(SessionRolePowers::class);
    }

    /**
     * Give the passkeys library its timeout, declare the settings and the notice to system admins, and
     * register the holder for a merge and the secrets' store.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(Authenticator::class, Passkey::class, RecoveryCode::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SecondFactorSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (SecondFactorSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        config(['passkeys.timeout' => 60000]);

        $this->app->make(NotificationCatalogue::class)->declare(self::resetToAdmins());
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SecondFactorReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(Authenticator::class, Passkey::class);

        // Once every part has booted, so the settings' own store stays the first the command walks.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('authenticatorSecrets', fn (): AuthenticatorSecrets => $this->app->make(AuthenticatorSecrets::class));
        });
    }

    /**
     * The notice that tells every system admin a person's second factor was reset (SEC-61).
     */
    private static function resetToAdmins(): NotificationEntry
    {
        $body = 'Hello {name}. The second factor of {person} in {organization} was reset at {when}. They sign in and set up a new one. If nobody meant to reset it, look into it immediately.';

        return new NotificationEntry(
            key: 'security.secondFactorResetToAdmins',
            hook: HookName::SecondFactorReset,
            receivers: ResetToSystemAdmins::class,
            audience: Audience::Role,
            group: NotificationGroup::Security,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('A second factor was reset', $body), Wording::short($body)],
            samples: [...NoticeValues::SAMPLES, 'person' => 'Another Person'],
        );
    }
}
