<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\CallerIdentifier;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\Search\SearchSource;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TokenScope;
use App\Enums\People\PersonInclude;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\Clients\ReadClient;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\SignIn\ActAtTokenEndpoint;
use App\Http\Middleware\SignIn\IssueInOneTransaction;
use App\Http\Middleware\SignIn\LimitTokenEndpoint;
use App\Http\Middleware\SignIn\RequireS256Challenge;
use App\Http\Middleware\SignIn\RespondInOAuthTerms;
use App\Http\Middleware\SignInPages\StartPagesSession;
use App\Http\Resources\SignIn\Client as ClientResource;
use App\Jobs\SignIn\PurgeOAuthRows;
use App\Listeners\SignIn\EndSessionsOnSignInAddressChange;
use App\Listeners\SignIn\EndSessionsOnSuspension;
use App\Models\SignIn\Client;
use App\Models\SignIn\LinkExchange;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Models\SignIn\SinglePurposeLink;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\SignIn\ClientPathResolver;
use App\Services\SignIn\ClientSearchSource;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\FingerprintClientRepository;
use App\Services\SignIn\FrontendCodes;
use App\Services\SignIn\LinkReferenceHolder;
use App\Services\SignIn\PassportCallerIdentifier;
use App\Services\SignIn\PersonalTokenPathResolver;
use App\Services\SignIn\PersonalTokenScopes;
use App\Services\SignIn\PersonalTokenScopesColumn;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignIn\PersonalTokensInclude;
use App\Services\SignIn\ReauthenticationService;
use App\Services\SignIn\ReuseRefusingAuthCodeRepository;
use App\Services\SignIn\ReuseRefusingRefreshTokenRepository;
use App\Services\SignIn\SigningKeys;
use App\Services\SignIn\SignInReferenceHolder;
use App\Services\SignIn\SignInSessionPathResolver;
use App\Services\SignIn\SignInSessionProvider;
use App\Services\SignIn\SignInSessionService;
use App\Services\SignIn\SignInSessionsInclude;
use App\Services\SignIn\TokenEndpointLimiter;
use App\Services\SignIn\TokenScopeSubjectResolver;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Hooks\HookListeners;
use App\Support\People\PersonReferenceHolders;
use App\Support\Search\SearchSources;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\NoConsentScreen;
use App\Support\SignIn\PassportWithoutCommands;
use App\Support\SignIn\PendingReauthenticationUses;
use App\Support\SignIn\ReauthenticationSwitch;
use App\Support\SignIn\RedirectUri;
use App\Support\SignIn\SignInPageUrls;
use App\Support\SignIn\SignInSettings;
use App\Support\SignIn\TokenEndpointCall;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\AuthManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\ClientRepository;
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
 * SEC-59, D167): Passport, used narrowly, under it the sign-in sessions, the caller identifier,
 * reauthentications, personal tokens and the registered clients.
 *
 * Passport is set up here and nowhere else. Its own routes are off, and two are registered with this
 * project's middleware, outside the API's group and under OAuth's own names: `GET /oauth/authorize`,
 * on the sign-in pages' browser session ({@see StartPagesSession}, so a session a frontend's key opened is
 * unknown there) and the PKCE check, which sends a browser that is not signed in to `/signIn` and back; and `POST /oauth/token`, under the sign-in rate limit class, acting as the
 * system. The device grant is off, and so are the password and implicit grants, by Passport's default.
 * What Passport signs in is the sign-in session, through the one user provider over live sessions. Its
 * client model is ours, its two scopes are the catalogue's, the two stores whose reuse it does not act
 * on are ours ({@see ReuseRefusingAuthCodeRepository}, {@see ReuseRefusingRefreshTokenRepository}), and so
 * is its check of a client's secret, against a fingerprint and not a slow hash
 * ({@see FingerprintClientRepository}): the only overrides of its internals. A token lasts the token
 * setting, a renewal value the idle limit, a personal token its own setting; each is read when Passport's server is made, once a process. Codes
 * and renewal values are sealed with a key derived from the master key, and the signing pair is loaded
 * from the file the keyring seals ({@see SigningKeys}), so the one master key starts the server. With
 * no sealed pair in place nothing is signed or checked, and Passport's own key file is never read.
 * Passport's service provider is registered here, without its console commands
 * ({@see PassportWithoutCommands}).
 *
 * The part binds the caller identifier and the reauthentication records the API layer stands on, resolves
 * `signInSessionId`, `personalTokenId` and `clientId`, registers its holder for a merge and its sealed
 * signing pair as a store the master key's replacement walks, declares its settings, and registers its listeners for a suspension and a changed sign-in address
 * ({@see EndSessionsOnSuspension}, {@see EndSessionsOnSignInAddressChange}).
 */
final class SignInServiceProvider extends ServiceProvider
{
    /** The authorization address of OAuth 2, which a client sends a person's browser to. */
    public const string AUTHORIZATION_URL = 'oauth/authorize';

    /** The token address of OAuth 2, where a client exchanges a code and renews a token. */
    public const string TOKEN_URL = 'oauth/token';

    /** Where the sealed signing pair is kept, under Laravel's storage folder. */
    private const string SIGNING_KEYS_FILE = 'signIn/tokenSigningKeys';

    /**
     * Bind the part's contracts and set Passport up.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->register(PassportWithoutCommands::class);
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;
        Passport::$passwordGrantEnabled = false;
        Passport::$implicitGrantEnabled = false;
        Passport::useClientModel(Client::class);
        // Passport's own configuration reads its keys from its own variables; the pair is ours alone.
        $this->app->make('config')->set(['passport.guard' => 'signIn', 'passport.private_key' => null, 'passport.public_key' => null]);

        $this->app->singleton(SignInSessionRepository::class, SignInSessionService::class);
        $this->app->singleton(SignInSessionService::class);
        $this->app->singleton(PendingReauthenticationUses::class);
        $this->app->singleton(TokenEndpointCall::class);
        $this->app->singleton(ReauthenticationService::class);
        $this->app->singleton(ReauthenticationRepository::class, ReauthenticationService::class);
        $this->app->singleton(ReauthenticationVerifier::class, ReauthenticationService::class);
        $this->app->singleton(CallerIdentifier::class, PassportCallerIdentifier::class);
        $this->app->singleton(ClientService::class);
        $this->app->singleton(PersonalTokenService::class);
        $this->app->singleton(PersonalTokenScopesColumn::class);
        $this->app->scoped(PersonalTokenScopes::class);
        $this->app->singleton(SignInPageUrls::class, static fn (): SignInPageUrls => new SignInPageUrls((string) config('app.url')));
        $this->app->singleton(SigningKeys::class, fn (): SigningKeys => new SigningKeys($this->app->make(Keyring::class), storage_path(self::SIGNING_KEYS_FILE)));
        $this->app->singleton(AuthorizationViewResponse::class, NoConsentScreen::class);
        $this->app->bind(AuthCodeRepository::class, ReuseRefusingAuthCodeRepository::class);
        $this->app->bind(RefreshTokenRepository::class, ReuseRefusingRefreshTokenRepository::class);
        $this->app->bind(ClientRepository::class, FingerprintClientRepository::class);
        $this->app->singleton(ClientPathResolver::class);
        $this->app->singleton(ClientSearchSource::class);
        $this->app->singleton(FrontendCodes::class);
        $this->app->singleton(LinkReferenceHolder::class);
        $this->app->singleton(NoConsentScreen::class);
        $this->app->singleton(PassportCallerIdentifier::class);
        $this->app->singleton(PersonalTokenPathResolver::class);
        $this->app->singleton(PersonalTokensInclude::class);
        $this->app->singleton(ReauthenticationSwitch::class);
        $this->app->singleton(RedirectUri::class);
        $this->app->singleton(SignInReferenceHolder::class);
        $this->app->singleton(SignInSessionPathResolver::class);
        $this->app->singleton(SignInSessionProvider::class);
        $this->app->singleton(SignInSessionsInclude::class);
        $this->app->singleton(TokenEndpointLimiter::class);
        $this->app->singleton(TokenScopeSubjectResolver::class);
    }

    /**
     * Declare the settings, give Passport its scopes, lifetimes, keys and user provider, register the two
     * OAuth addresses, resolve the part's path parameters and register the client's answer a write's If-Match
     * is compared with, schedule the daily purge of the library's rows, and forget a reauthentication named
     * for a call that ended without claiming it.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A use of an emailed link is named by the link's person, and a confirming by the sign-in's person.
        $recordNames->addNamedBy(LinkExchange::class, $recordNames->byWayOf(LinkExchange::class, 'single_purpose_link_id', 'person_id'));
        $recordNames->addNamedBy(Reauthentication::class, $recordNames->byWayOf(Reauthentication::class, 'sign_in_session_id', 'person_id'));
        $recordNames->addThroughParent(SinglePurposeLink::class);
        $this->app->make(AuditRecordNames::class)->add(Client::class);
        $this->app->make(AuditRecordNames::class)->addThroughParent(SignInSession::class);
        $this->app->make(RecordIncludes::class)->add(PersonInclude::SignInSessions, fn (): RecordInclude => $this->app->make(SignInSessionsInclude::class));
        $this->app->make(RecordIncludes::class)->add(PersonInclude::PersonalTokens, fn (): RecordInclude => $this->app->make(PersonalTokensInclude::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Clients, fn (): SearchSource => $this->app->make(ClientSearchSource::class));

        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SignInSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (SignInSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        $this->setUpPassport();
        $this->registerUrls();

        $paths = $this->app->make(PathRecords::class);
        $paths->register('signInSessionId', fn (): PathRecordResolver => $this->app->make(SignInSessionPathResolver::class));
        $paths->register('personalTokenId', fn (): PathRecordResolver => $this->app->make(PersonalTokenPathResolver::class));
        $paths->register('clientId', fn (): PathRecordResolver => $this->app->make(ClientPathResolver::class));
        $paths->registerResource('clientId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'clientId', Client::class, ReadClient::class, static fn (Client $client): ClientResource => ClientResource::of($client)));

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SignInReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(SignInSession::class);
        $this->app->make(ReencryptableStores::class)->add('tokenSigningKeys', fn (): SigningKeys => $this->app->make(SigningKeys::class));

        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(EndSessionsOnSuspension::HOOK, EndSessionsOnSuspension::class);
        $listeners->listen(EndSessionsOnSignInAddressChange::HOOK, EndSessionsOnSignInAddressChange::class);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeOAuthRows::class)->daily();
        });

        // A reauthentication named for a call is not carried to the next call, whether or not its transaction claimed it.
        Event::listen(RequestHandled::class, function (): void {
            $this->app->make(ReauthenticationService::class)->forgetPending();
        });
    }

    /**
     * Passport's scopes, user provider, lifetimes and keys.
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
                if ($pair === null) {
                    // Passport would otherwise read an unsealed key file (SEC-64): a missing pair fails loudly.
                    throw new \RuntimeException('No sealed signing pair is in place, so no token can be signed or checked: make one with mh signIn make-signing-key.');
                }
                $config->set('passport.private_key', $pair->privateKey);
                $config->set('passport.public_key', $pair->publicKey);
            });
        }

        // A token refused at the guard is an expected answer, not a failure for the error log. A browser
        // the authorization address finds not signed in is sent to the sign-in page, which sends it back
        // once the person has signed in (Laravel keeps the address it came from in the browser session).
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->dontReport(OAuthServerException::class);
                $handler->renderable(static fn (AuthenticationException $exception, Request $request): ?RedirectResponse => $request->is('oauth/authorize')
                    ? redirect()->guest(SignInPageUrls::SIGN_IN_PATH)
                    : null);
            }
        });
    }

    /**
     * The two OAuth addresses, outside the API's group, under OAuth's names (API-14), each limited under
     * the sign-in class before anything else is done (SEC-7): the authorization address by the browser's
     * address, before a browser session is opened for it; the token address by the address of the browser
     * a frontend's key states, or else the connection's ({@see LimitTokenEndpoint}), and then in one
     * transaction, as the system. Both answer in OAuth's
     * terms through the global step that comes first ({@see RespondInOAuthTerms}).
     */
    private function registerUrls(): void
    {
        Route::get(self::AUTHORIZATION_URL, [AuthorizationController::class, 'authorize'])
            ->middleware([RateLimit::using(RateLimitClass::SignIn), StartPagesSession::class, RequireS256Challenge::class])
            ->name('passport.authorizations.authorize');
        Route::post(self::TOKEN_URL, [AccessTokenController::class, 'issueToken'])
            ->middleware([LimitTokenEndpoint::class, ActAtTokenEndpoint::class, IssueInOneTransaction::class])
            ->name('passport.token');
    }
}
