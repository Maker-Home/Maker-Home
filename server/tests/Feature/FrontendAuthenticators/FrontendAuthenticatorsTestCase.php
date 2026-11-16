<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendAuthenticators;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\HookName;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as AuthenticatorCodes;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FirstParty\FirstPartyTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\MemoryLogger;
use Tests\Support\SecondFactor\ClockedAppCodes;

/**
 * The base of the tests of the tag `frontendAuthenticators`: each operation called through the whole
 * kernel by a first-party frontend of the test's own, with its marked key and the person's token, for a
 * browser signed in to the token's sign-in session through that key. Reauthentications are given unless a test
 * takes them back, the log is kept in memory, and each test states a caller's address of its own, so one
 * test's calls are never counted against another's. The test's time stands still unless the test moves
 * it, and an app's codes are made and checked by that clock, so a code is never stale when it arrives.
 */
abstract class FrontendAuthenticatorsTestCase extends FirstPartyTestCase
{
    protected ScriptedReauthentications $reauthentications;

    protected MemoryLogger $log;

    protected SecondFactorService $factors;

    protected Google2FA $codes;

    protected PublicIdGenerator $ids;

    /** How many addresses this run has handed out. */
    private static int $addresses = 0;

    /** The caller's address this test states. */
    private string $address = '';

    /** The tables a secret could reach, beside the log and the browser's session. */
    private const array LEAK_TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'security_events', 'jobs', 'failed_jobs', 'idempotency_keys', 'authenticators', 'recovery_codes'];

    /**
     * Each leak table's highest id when the test began, so only this test's rows are searched.
     *
     * @var array<string, int>
     */
    private array $before = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        // The test's time stands still, and the app's codes are made and checked by its clock alone.
        $this->freezeTime();
        $this->codes = new ClockedAppCodes($this->app->make(ClockInterface::class));
        $this->app->instance(AuthenticatorCodes::class, new TwoFactorAuthenticationProvider($this->codes));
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
        $this->factors = $this->app->make(SecondFactorService::class);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->address = '2001:db8:47:'.dechex(++self::$addresses).'::1';
        foreach (self::LEAK_TABLES as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
    }

    /**
     * A person signed in through the test's frontend: the sign-in session, its token and the handle of a
     * browser signed in to it through the frontend's key.
     *
     * @param  ?Person  $person  Who; a new person with a sign-in when null.
     * @param  bool  $secondFactor  Whether the person has an authenticator app set up and proven in the session.
     * @return array{person: Person, session: SignInSession, handle: string, token: array<string, string>}
     */
    protected function signedIn(?Person $person = null, bool $secondFactor = true): array
    {
        $signedIn = $this->callers->signedIn($person, secondFactor: $secondFactor);

        return [
            'person' => $signedIn['person'],
            'session' => $signedIn['session'],
            'handle' => $this->frontends->signedInHandle($this->frontend, $signedIn['session']),
            'token' => $signedIn['headers'],
        ];
    }

    /**
     * Call an operation of the tag as the frontend does for a signed-in browser.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path under `/api/v1`, such as `/people/<id>/secondFactors`.
     * @param  array{handle: string, token: array<string, string>}  $as  Who calls, as {@see signedIn()} gave them.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @return TestResponse<Response>
     */
    protected function as(string $method, string $path, array $as, ?array $body = null): TestResponse
    {
        return $this->callOperation($method, '/api/v1'.$path, $body, $this->frontend->headers($as['handle'], [
            ...$as['token'],
            TrustedCallerAddress::STATED_ADDRESS_HEADER => $this->address,
        ]));
    }

    /**
     * The caller's address this test states.
     */
    protected function statedAddress(): string
    {
        return $this->address;
    }

    /**
     * The path of a person's records under the tag.
     *
     * @param  Person  $person  The person.
     * @param  string  $rest  What follows, such as `secondFactors`.
     */
    protected function of(Person $person, string $rest): string
    {
        return '/people/'.$person->public_id.'/'.$rest;
    }

    /**
     * The code an app shows now for a secret as beginAuthenticatorSetUp answered it.
     *
     * @param  string  $answered  The secret in groups of four.
     */
    protected function codeFor(string $answered): string
    {
        return $this->codes->getCurrentOtp(str_replace(' ', '', $answered));
    }

    /**
     * The facts of each hook of one name announced, in order.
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
     * Assert that none of the values is in the log, any of the tables a secret could reach, the browsers'
     * sessions or the texts given.
     *
     * @param  list<string>  $values  The secrets.
     * @param  list<string>  $handles  The browsers whose sessions are searched.
     * @param  list<string>  $texts  More to search, such as an answer that must not carry them.
     */
    protected function assertNowhere(array $values, array $handles, array $texts = []): void
    {
        $everything = [(string) json_encode($this->log->entries()), ...$texts];
        foreach ($this->log->entries() as $entry) {
            foreach ($entry['context'] as $value) {
                if ($value instanceof \Throwable) {
                    $everything[] = $value->getMessage()."\n".$value->getTraceAsString();
                }
            }
        }
        foreach (self::LEAK_TABLES as $table) {
            $everything[] = (string) json_encode(DB::table($table)->where('id', '>', $this->before[$table])->get());
        }
        foreach ($handles as $handle) {
            $everything[] = $this->sessionHeld($handle);
        }
        foreach ($values as $value) {
            $this->assertNotSame('', $value);
            $word = '/(?<![A-Za-z0-9])'.preg_quote($value, '/').'(?![A-Za-z0-9])/';
            foreach ($everything as $text) {
                $this->assertDoesNotMatchRegularExpression($word, $text, "The value {$value} is kept or shown.");
            }
        }
    }
}
