<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SecondFactor\WrongAnswers;
use App\Services\SignIn\SigningKeys;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as AuthenticatorCodes;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\SecondFactor\ClockedAppCodes;
use Tests\Support\StaticSettings;

/**
 * The base of the second factor part's integration tests: every step real, end to end. People sign in
 * through the sign-in part's fixture and carry a token, the permission function is the real one over real
 * roles, and whether a role's powers are live is this part's own answer. Reauthentications are given unless a
 * test takes them back, hooks are recorded, the log is kept in memory, every setting is at its default as
 * a value a test can change, and a person acts for the setup's writes.
 *
 * Each test calls from an address of its own, so that one test's refused calls are never counted against
 * another's.
 */
abstract class SecondFactorTestCase extends ApiTestCase
{
    protected RecordingHookAnnouncer $hooks;

    protected ScriptedReauthentications $reauthentications;

    protected StaticSettings $settings;

    protected MemoryLogger $log;

    protected CallerFixture $callers;

    protected PersonFixture $people;

    protected SecondFactorService $factors;

    protected SecondFactorChecks $checks;

    protected SignInSessions $sessions;

    protected Google2FA $codes;

    protected PublicIdGenerator $ids;

    /** How many addresses this run has handed out. */
    private static int $addresses = 0;

    /** The tables a secret could leak into. */
    private const array LEAK_TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'security_events', 'authenticators', 'recovery_codes'];

    /**
     * Each leak table's highest id when the test began: the rows the run's earlier tests wrote are not
     * this test's, and a six-digit code would turn up by chance among their timestamps.
     *
     * @var array<string, int>
     */
    private array $before = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        // The app's codes are made and checked at one time step, the one the test began in, as a phone and the
        // server would agree on, so a code drawn for a step is not gone stale when the machine's own clock
        // crosses into the next one. Moving the test's time moves no code, as it never moved the machine's.
        $this->codes = new ClockedAppCodes(new StoppedClock($this->app->make(ClockInterface::class)->now()));
        $this->app->instance(AuthenticatorCodes::class, new TwoFactorAuthenticationProvider($this->codes));
        $this->app->instance(Google2FA::class, $this->codes);
        // The run's first test migrates, and what that makes holds the announcer, the settings and the log
        // that were bound then.
        foreach ([
            SecondFactorService::class, SecondFactorStates::class, SecondFactorCheckService::class, SecondFactorChecks::class, WrongAnswers::class,
            SessionRolePowers::class, RolePowers::class, PermissionFunction::class, PermissionAnswer::class,
            SignInSessions::class, RoleGrantService::class, SystemAdmins::class, RoleService::class,
        ] as $holds) {
            $this->app->forgetInstance($holds);
        }
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->callers = $this->app->make(CallerFixture::class);
        $this->people = $this->app->make(PersonFixture::class);
        $this->factors = $this->app->make(SecondFactorService::class);
        $this->checks = $this->app->make(SecondFactorChecks::class);
        $this->sessions = $this->app->make(SignInSessions::class);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $n = self::$addresses++;
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:23:'.dechex($n + 1).'::1']);
        foreach (self::LEAK_TABLES as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
    }

    /**
     * Call an operation, as the base class does, each call as a request of its own.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        Once::flush();

        return parent::callOperation($method, $uri, $body, $headers);
    }

    /**
     * Give a person a role of this test's own: every area at none but those named, and the permissions
     * apart given.
     *
     * @param  Person  $person  The person.
     * @param  array<string, Level>  $levels  Area value to level.
     * @param  list<Permission>  $apart  The role's permissions apart.
     */
    protected function giveRole(Person $person, array $levels = [Area::Members->value => Level::Manage], array $apart = []): void
    {
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($all), $apart));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
    }

    /**
     * A person with an authenticator app set up, and the app's secret.
     *
     * @return array{person: Person, secret: string, recoveryCodes: list<string>}
     */
    protected function withAuthenticator(): array
    {
        $person = $this->people->withSignIn();
        $secret = $this->factors->newAuthenticator($person)->secret;
        $setUp = $this->factors->setUpAuthenticator($person, 'Phone', $secret, $this->codes->getCurrentOtp($secret));
        $this->assertNotInstanceOf(Refusal::class, $setUp);

        return ['person' => $person, 'secret' => $secret, 'recoveryCodes' => $setUp->recoveryCodes];
    }

    /**
     * A browser's session the person has just signed in with their password.
     *
     * @param  Person  $person  The person.
     */
    protected function browserSession(Person $person): SignInSession
    {
        return $this->sessions->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
    }

    /**
     * A session read again from the database.
     *
     * @param  SignInSession  $session  The session as the test holds it.
     */
    protected function stored(SignInSession $session): SignInSession
    {
        return (new SignInSession)->newQuery()->whereKey($session->id)->firstOrFail();
    }

    /**
     * The hooks of a name announced so far, with what each was about.
     *
     * @param  HookName  $hook  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $hook): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$name, $facts]) {
            if ($name === $hook) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * Fail if any row this test stored where a secret could leak, any log line or any of the answers holds
     * one of the values. A value is looked for as a whole word, not inside a longer run of letters and
     * digits, so a six-digit code is not found by chance inside the hex of an audit entry's fingerprint.
     *
     * @param  list<string>  $values  The secrets and codes.
     * @param  list<string>  $answers  Bodies of answers.
     */
    protected function assertNowhere(array $values, array $answers = []): void
    {
        $everything = [(string) json_encode($this->log->entries()), ...$answers];
        foreach (self::LEAK_TABLES as $table) {
            $everything[] = (string) json_encode(DB::table($table)->where('id', '>', $this->before[$table])->get());
        }
        foreach ($values as $value) {
            $word = '/(?<![A-Za-z0-9])'.preg_quote($value, '/').'(?![A-Za-z0-9])/';
            foreach ($everything as $text) {
                $this->assertDoesNotMatchRegularExpression($word, $text, "The value {$value} is stored or shown.");
            }
        }
    }
}
