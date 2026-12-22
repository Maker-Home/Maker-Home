<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\FrontendOrigins;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignInPages\BreachedPasswords;
use App\Contracts\SignInPages\GuessHolds;
use App\Contracts\SignInPages\RecoveryStamps;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\SettingGroup;
use App\Listeners\SignInPages\ConfirmTypedMessageAddress;
use App\Models\SignInPages\Password;
use App\Models\SignInPages\SignInLink;
use App\Services\Audit\AuditRecordNames;
use App\Services\SignInPages\AddressFingerprints;
use App\Services\SignInPages\AdminAdditions;
use App\Services\SignInPages\ClientOrigins;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Services\SignInPages\FrontendHome;
use App\Services\SignInPages\HeldGuessEvents;
use App\Services\SignInPages\KnownBrowsers;
use App\Services\SignInPages\LinkAddressLimits;
use App\Services\SignInPages\LinkAsks;
use App\Services\SignInPages\LinkLandings;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\MessageAddressAsks;
use App\Services\SignInPages\MessageAddressConfirmations;
use App\Services\SignInPages\NoKnownBreaches;
use App\Services\SignInPages\PasswordChanges;
use App\Services\SignInPages\PasswordChecks;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\QueuedSetUpLinks;
use App\Services\SignInPages\SecurityReauthentications;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInAddressRequests;
use App\Services\SignInPages\SignInAddressUndos;
use App\Services\SignInPages\SignInChallenges;
use App\Services\SignInPages\SignInLinks;
use App\Services\SignInPages\SignInPageChallenges;
use App\Services\SignInPages\SignInPagesReferenceHolder;
use App\Services\SignInPages\SignIns;
use App\Services\SignInPages\StoredRecoveryStamps;
use App\Services\SignInPages\SystemAdminsOnFile;
use App\Services\SignInPages\TemporaryPasswords;
use App\Services\SignInPages\WrongPasswords;
use App\Services\System\OrganizationLogos;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\SignInSettings;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesQueue;
use App\Support\SignInPages\SignInPagesSettings;
use App\Support\SignInPages\SignInPagesUrls;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\ServiceProvider;

/**
 * The sign-in pages (docs/design.md API-13, SEC-16, SEC-20, SEC-32, SEC-59, MEM-21, OPS-31): the
 * server's own pages under `/signIn`, on Laravel's session guard, hasher, validator, limiter and
 * forgery check. Their routes are `routes/signIn/pages.php`.
 *
 * The part binds the people part's {@see SignInAddressConfirmations} for real, in place of the people
 * part's stand-in, since a new sign-in address is confirmed on these pages, and binds the source of
 * breached passwords to its stand-in that knows none, until a source is chosen. It binds {@see SetUpLinks},
 * by which joining and a family plan's addition send a new person their set-up link, to its queued sender. The step after the first
 * factor ({@see SecondFactorStep}) is the second factor's pages' to bind. It declares its settings and
 * its notices, registers its holder of passwords and links for a merge, and listens for an address for
 * messages typed here, to send it the link that confirms it ({@see ConfirmTypedMessageAddress}). The
 * pages' layout is given the organization's name from its settings, so no page writes it in, and its logo's
 * id, width and height where it has one, which the layout draws in place of the name (OPS-9). It sets how long the
 * browser's session at the pages lives from its setting, never less than a sign-in session's greatest
 * age, so a browser signed in there stays signed in, and known, as long as its sign-in session (R93).
 */
final class SignInPagesServiceProvider extends ServiceProvider
{
    /** The view every sign-in page is drawn in. */
    private const string LAYOUT = 'signIn.layout';

    /**
     * Bind the part's services and the two contracts it provides.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SignInAddressConfirmations::class, SignInAddressRequests::class);
        $this->app->singleton(SignInPagesUrls::class, static fn (): SignInPagesUrls => new SignInPagesUrls((string) config('app.url')));
        $this->app->singleton(SignInPagesQueue::class);
        $this->app->singleton(SignInChallenges::class);
        $this->app->singleton(SignInPageChallenges::class);
        $this->app->singleton(BreachedPasswords::class, NoKnownBreaches::class);
        $this->app->singleton(GuessHolds::class, HeldGuessEvents::class);
        $this->app->singleton(RecoveryStamps::class, StoredRecoveryStamps::class);
        $this->app->singleton(SetUpLinks::class, QueuedSetUpLinks::class);
        $this->app->singleton(FrontendOrigins::class, FrontendHome::class);
        $this->app->singleton(AddressFingerprints::class);
        $this->app->singleton(ClientOrigins::class);
        $this->app->singleton(DevelopmentSignIns::class);
        $this->app->singleton(FrontendHome::class);
        $this->app->singleton(HeldGuessEvents::class);
        $this->app->singleton(KnownBrowsers::class);
        $this->app->singleton(LinkAddressLimits::class);
        $this->app->singleton(LinkAsks::class);
        $this->app->singleton(LinkLandings::class);
        $this->app->singleton(LinkMessages::class);
        $this->app->singleton(MessageAddressAsks::class);
        $this->app->singleton(MessageAddressConfirmations::class);
        $this->app->singleton(NoKnownBreaches::class);
        $this->app->singleton(PasswordChanges::class);
        $this->app->singleton(PasswordChecks::class);
        $this->app->singleton(Passwords::class);
        $this->app->singleton(QueuedSetUpLinks::class);
        $this->app->singleton(SampleAdmin::class);
        $this->app->singleton(SecurityReauthentications::class);
        $this->app->singleton(SignInAccounts::class);
        $this->app->singleton(SignInAddressUndos::class);
        $this->app->singleton(SignInLinks::class);
        $this->app->singleton(SignInPagesReferenceHolder::class);
        $this->app->singleton(SignIns::class);
        $this->app->singleton(StoredRecoveryStamps::class);
        $this->app->singleton(TemporaryPasswords::class);
        $this->app->singleton(WrongPasswords::class);
        $this->app->singleton(SystemAdminsOnFile::class);
        $this->app->singleton(AdminAdditions::class);
    }

    /**
     * Declare the settings and the notices, and register the holder for a merge.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(Password::class, SignInLink::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SignInPagesSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (SignInPagesSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (SignInPagesNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $listeners = $this->app->make(HookListeners::class);
        foreach (ConfirmTypedMessageAddress::HOOKS as $hook) {
            $listeners->listen($hook, ConfirmTypedMessageAddress::class);
        }

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SignInPagesReferenceHolder::class));

        $this->app->make(ViewFactory::class)->composer(self::LAYOUT, function (View $view): void {
            $view->with('organization', $this->organizationName());
            $view->with('logo', $this->logo());
        });

        $this->callAfterResolving('session', function (): void {
            $settings = $this->app->make(SettingsReader::class);
            $seconds = max($settings->integer(SignInPagesSettings::SIGN_IN_PAGES_SESSION_SECONDS), $settings->integer(SignInSettings::GREATEST_AGE_SECONDS));
            config(['session.lifetime' => intdiv($seconds + 59, 60)]);
        });
    }

    /**
     * The organization's logo's id, width and height, for the pages' layout; null where there is none, or
     * where it cannot be read, so the page that says something went wrong is still drawn.
     *
     * @return array{id: string, width: int, height: int}|null
     */
    private function logo(): ?array
    {
        try {
            $logo = $this->app->make(OrganizationLogos::class)->now();
        } catch (\Throwable) {
            return null;
        }

        return $logo === null ? null : ['id' => $logo[0]->public_id, 'width' => $logo[0]->width, 'height' => $logo[0]->height];
    }

    /**
     * The organization's name, from its settings, for the pages' layout; empty where the settings cannot
     * be read, so the page that says something went wrong is still drawn.
     */
    private function organizationName(): string
    {
        try {
            return $this->app->make(SettingsReader::class)->text(SystemSettings::ORGANIZATION_NAME);
        } catch (\Throwable) {
            return '';
        }
    }
}
