<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\CallerIdentifier;
use App\Contracts\FreshProofVerifier;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\FreshProofs;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\SignIn\ActAtTokenAddress;
use App\Http\Middleware\SignIn\AnswerInOAuthTerms;
use App\Http\Middleware\SignIn\RequireS256Challenge;
use App\Listeners\SignIn\EndSessionsOnSignInAddressChange;
use App\Listeners\SignIn\EndSessionsOnSuspension;
use App\Models\SignIn\Client;
use App\Services\SignIn\ClientPathResolver;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\FreshProofService;
use App\Services\SignIn\PassportCallerIdentifier;
use App\Services\SignIn\PersonalTokenPathResolver;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignIn\ReuseRefusingAuthCodeRepository;
use App\Services\SignIn\ReuseRefusingRefreshTokenRepository;
use App\Services\SignIn\SigningKeys;
use App\Services\SignIn\SignInReferenceHolder;
use App\Services\SignIn\SignInSessionPathResolver;
use App\Services\SignIn\SignInSessionProvider;
use App\Services\SignIn\SignInSessionService;
use App\Support\Api\PathRecords;
use App\Support\Hooks\HookListeners;
use App\Support\People\PersonReferenceHolders;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\NoConsentScreen;
use App\Support\SignIn\PendingProofUses;
use App\Support\SignIn\SignInPageAddresses;
use App\Support\SignIn\SignInSettings;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Passport;
use Laravel\Passport\PersonalAccessTokenFactory;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;

/**
 * The sign-in part (docs/design.md section 5.3, API-13 to API-18, API-24, SSO-12 to SSO-18, SEC-21,
 * SEC-59, D167): Passport, used narrowly, under it the sign-in sessions, the caller identifier, fresh
 * proofs, personal tokens and the registered clients.
 *
 * Passport is set up here and nowhere else. Its own routes are off, and two are registered with this
 * project's middleware, outside the API's group and under OAuth's own names: `GET /oauth/authorize`,
 * on the sign-in pages' browser session and the PKCE check, which sends a browser that is not signed in
 * to `/signIn` and back; and `POST /oauth/token`, under the sign-in rate limit class, acting as the
 * system. The device grant is off, and so are the password and implicit grants, by Passport's default.
 * What Passport signs in is the sign-in session, through the one provider over live sessions. Its
 * client model is ours, its two scopes are the catalogue's, and the two stores whose reuse it does not
 * act on are ours ({@see ReuseRefusingAuthCodeRepository}, {@see ReuseRefusingRefreshTokenRepository}):
 * the only override of its internals. A token lasts the token setting, a renewal value the idle limit,
 * a personal token its own setting; each is read when Passport's server is made, once a process. Codes
 * and renewal values are sealed with a key derived from the master key, and the signing pair is loaded
 * from the file the keyring seals ({@see SigningKeys}), so the one master key starts the server.
 *
 * The part binds the caller identifier and the fresh-proof records the API layer stands on, resolves
 * `signInSessionId`, `personalTokenId` and `clientId`, registers its holder for a merge, declares its
 * settings, and registers its listeners for a suspension and a changed sign-in address
 * ({@see EndSessionsOnSuspension}, {@see EndSessionsOnSignInAddressChange}).
 */
final class SignInServiceProvider extends ServiceProvider
{
    /** Where the sealed signing pair is kept, under Laravel's storage folder. */
    private const string SIGNING_KEYS_FILE = 'signIn/tokenSigningKeys';

    /**
     * Bind the part's contracts and set Passport up.
     */
    #[\Override]
    public function register(): void
    {
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;
        Passport::$passwordGrantEnabled = false;
        Passport::$implicitGrantEnabled = false;
        Passport::useClientModel(Client::class);
        // Passport's own configuration reads its keys from its own variables; the pair is ours alone.
        $this->app->make('config')->set(['passport.guard' => 'signIn', 'passport.private_key' => null, 'passport.public_key' => null]);

        $this->app->singleton(SignInSessions::class, SignInSessionService::class);
        $this->app->singleton(SignInSessionService::class);
        $this->app->singleton(PendingProofUses::class);
        $this->app->singleton(FreshProofService::class);
        $this->app->singleton(FreshProofs::class, FreshProofService::class);
        $this->app->singleton(FreshProofVerifier::class, FreshProofService::class);
        $this->app->singleton(CallerIdentifier::class, PassportCallerIdentifier::class);
        $this->app->singleton(ClientService::class);
        $this->app->singleton(PersonalTokenService::class);
        $this->app->singleton(SignInPageAddresses::class, static fn (): SignInPageAddresses => new SignInPageAddresses((string) config('app.url')));
        $this->app->singleton(SigningKeys::class, fn (): SigningKeys => new SigningKeys($this->app->make(Keyring::class), storage_path(self::SIGNING_KEYS_FILE)));
        $this->app->singleton(AuthorizationViewResponse::class, NoConsentScreen::class);
        $this->app->bind(AuthCodeRepository::class, ReuseRefusingAuthCodeRepository::class);
        $this->app->bind(RefreshTokenRepository::class, ReuseRefusingRefreshTokenRepository::class);
    }

    /**
     * Declare the settings, give Passport its scopes, lifetimes, keys and provider, register the two
     * OAuth addresses, resolve the part's path parameters, and use up fresh proofs as calls commit.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SignInSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (SignInSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        $this->setUpPassport();
        $this->registerAddresses();

        $paths = $this->app->make(PathRecords::class);
        $paths->register('signInSessionId', fn (): PathRecordResolver => $this->app->make(SignInSessionPathResolver::class));
        $paths->register('personalTokenId', fn (): PathRecordResolver => $this->app->make(PersonalTokenPathResolver::class));
        $paths->register('clientId', fn (): PathRecordResolver => $this->app->make(ClientPathResolver::class));

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SignInReferenceHolder::class));

        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(EndSessionsOnSuspension::HOOK, EndSessionsOnSuspension::class);
        $listeners->listen(EndSessionsOnSignInAddressChange::HOOK, EndSessionsOnSignInAddressChange::class);

        Event::listen(TransactionCommitting::class, function (TransactionCommitting $event): void {
            if ($event->connection->getName() === $this->app->make('db')->getDefaultConnection()) {
                $this->app->make(FreshProofService::class)->usePending();
            }
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if ($event->connection->transactionLevel() === 0) {
                $this->app->make(FreshProofService::class)->forgetPending();
            }
        });
        Event::listen(RequestHandled::class, function (): void {
            $this->app->make(FreshProofService::class)->forgetPending();
        });
    }

    /**
     * Passport's scopes, provider, lifetimes and keys.
     */
    private function setUpPassport(): void
    {
        $scopes = [];
        foreach (TokenScope::cases() as $scope) {
            $scopes[$scope->value] = $scope->value;
        }
        Passport::tokensCan($scopes);
        Passport::encryptTokensUsing(fn (): string => bin2hex($this->app->make(Keyring::class)->derivedKey(new KeyPurpose('oauthCodes', 1))));

        $this->callAfterResolving('auth', function (AuthManager $auth): void {
            $auth->provider('signInSessions', fn (): SignInSessionProvider => $this->app->make(SignInSessionProvider::class));
        });
        $this->app->beforeResolving(AuthorizationServer::class, function (): void {
            $settings = $this->app->make(SettingsReader::class);
            Passport::tokensExpireIn(new \DateInterval('PT'.$settings->integer(SignInSettings::TOKEN_SECONDS).'S'));
            Passport::refreshTokensExpireIn(new \DateInterval('PT'.$settings->integer(SignInSettings::IDLE_SECONDS).'S'));
        });
        $this->app->beforeResolving(PersonalAccessTokenFactory::class, function (): void {
            Passport::personalAccessTokensExpireIn(new \DateInterval('PT'.$this->app->make(SettingsReader::class)->integer(SignInSettings::PERSONAL_TOKEN_SECONDS).'S'));
        });

        // The pair is read when Passport first needs it, so a process that makes it (an install, a
        // fixture) uses it at once, and one that never signs or checks a token never opens it.
        foreach ([AuthorizationServer::class, ResourceServer::class, PersonalAccessTokenFactory::class] as $needsKeys) {
            $this->app->beforeResolving($needsKeys, function (): void {
                $config = $this->app->make('config');
                if ($config->get('passport.private_key') !== null) {
                    return;
                }
                $pair = $this->app->make(SigningKeys::class)->load();
                if ($pair !== null) {
                    $config->set('passport.private_key', $pair->privateKey);
                    $config->set('passport.public_key', $pair->publicKey);
                }
            });
        }

        // A token refused at the guard is an expected answer, not a failure for the error log. A browser
        // the authorization address finds not signed in is sent to the sign-in page, which sends it back
        // once the person has signed in (Laravel keeps the address it came from in the browser session).
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->dontReport(OAuthServerException::class);
                $handler->renderable(static fn (AuthenticationException $exception, Request $request): ?RedirectResponse => $request->is('oauth/authorize')
                    ? redirect()->guest(SignInPageAddresses::SIGN_IN_PATH)
                    : null);
            }
        });
    }

    /**
     * The two OAuth addresses, outside the API's group, under OAuth's names (API-14).
     */
    private function registerAddresses(): void
    {
        Route::get('oauth/authorize', [AuthorizationController::class, 'authorize'])
            ->middleware([StartSession::class, RequireS256Challenge::class])
            ->name('passport.authorizations.authorize');
        Route::post('oauth/token', [AccessTokenController::class, 'issueToken'])
            ->middleware([AnswerInOAuthTerms::class, RateLimit::using(RateLimitClass::SignIn), ActAtTokenAddress::class])
            ->name('passport.token');
    }
}
