<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\HookName;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\PermissionFunction;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\SecondFactor\FactorSetUp;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as AuthenticatorCodes;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SignInPages\SignInPagesTestCase;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\SecondFactor\ClockedAppCodes;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The base of the second factor's pages' integration tests: the sign-in pages' browser, through the whole
 * kernel, with the second factor part's real services, the log kept in memory and hooks recorded.
 *
 * An authenticator app's codes are made from its secret for the time step now, or one either side, as
 * the server accepts them, so a test can use a code its set-up did not. Both the test and the server take
 * the step from a clock stopped at the moment the test began.
 */
abstract class SecondFactorPagesTestCase extends SignInPagesTestCase
{
    protected MemoryLogger $log;

    protected SecondFactorService $factors;

    protected Google2FA $codes;

    /** @var array<string, list<int>> The time steps each app's codes were drawn for, by secret. */
    private array $stepsUsed = [];

    /** The tables a secret could leak into. */
    private const array LEAK_TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'security_events', 'authenticators', 'recovery_codes', 'jobs'];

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
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        // The app's codes are made and checked at one time step, the one the test began in, as a phone and the
        // server would agree on, so a code drawn for a step is not gone stale when the machine's own clock
        // crosses into the next one. Moving the test's time moves no code, as it never moved the machine's.
        $this->codes = new ClockedAppCodes(new StoppedClock($this->app->make(ClockInterface::class)->now()));
        $this->app->instance(AuthenticatorCodes::class, new TwoFactorAuthenticationProvider($this->codes));
        $this->app->instance(Google2FA::class, $this->codes);
        // What the run's first test made holds the announcer, the settings and the log that were bound then.
        foreach ([
            SecondFactorService::class, SecondFactorStates::class, SecondFactorCheckService::class, SecondFactorChecks::class, WrongAnswers::class,
            SessionRolePowers::class, RolePowers::class, PermissionFunction::class, PermissionAnswer::class,
        ] as $holds) {
            $this->app->forgetInstance($holds);
        }
        $this->factors = $this->app->make(SecondFactorService::class);
        foreach (self::LEAK_TABLES as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
    }

    /**
     * A person with a password and an authenticator app, its secret and their recovery codes.
     *
     * @param  ?Person  $person  The person; a new one with a sign-in when null.
     * @return array{person: Person, secret: string, recoveryCodes: list<string>}
     */
    protected function withAuthenticator(?Person $person = null): array
    {
        $person ??= $this->people->withSignIn();
        $this->givePassword($person);
        $secret = $this->factors->newAuthenticator($person)->secret;
        $this->stepsUsed[$secret] = [(int) $this->codes->getTimestamp()];
        $setUp = $this->factors->setUpAuthenticator($person, 'Phone', $secret, $this->codes->oathTotp($secret, $this->stepsUsed[$secret][0]));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);

        return ['person' => $person, 'secret' => $secret, 'recoveryCodes' => $setUp->recoveryCodes];
    }

    /**
     * A person with a password and a passkey registered from a software authenticator, and the device.
     *
     * @return array{person: Person, device: SoftwareAuthenticator}
     */
    protected function withPasskey(): array
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Security key', $registration->kept, $device->register($registration->forBrowser)));

        return ['person' => $person, 'device' => $device];
    }

    /**
     * A code the app makes from the secret that no earlier code of this test was, for a time step the
     * checker takes now: the next step, the one before, or the one now, whichever is not used yet. The
     * steps are counted from the time each code is drawn, so a test that runs across the edge of a step
     * never draws a code it used before.
     *
     * @param  string  $secret  The app's secret.
     */
    protected function nextCode(string $secret): string
    {
        $now = (int) $this->codes->getTimestamp();
        foreach ([$now + 1, $now - 1, $now] as $step) {
            if (! in_array($step, $this->stepsUsed[$secret] ?? [], true)) {
                $this->stepsUsed[$secret][] = $step;

                return $this->codes->oathTotp($secret, $step);
            }
        }

        throw new \LogicException('A test draws at most two codes beside the one its set-up used, within one time step.');
    }

    /**
     * A code that is not right for the secret now, nor either side of now.
     *
     * @param  string  $secret  The app's secret.
     */
    protected function wrongCode(string $secret): string
    {
        $now = (int) $this->codes->getTimestamp();
        $right = [$this->codes->oathTotp($secret, $now - 1), $this->codes->oathTotp($secret, $now), $this->codes->oathTotp($secret, $now + 1)];
        for ($candidate = 100000; ; $candidate++) {
            $code = str_pad((string) $candidate, 6, '0', STR_PAD_LEFT);
            if (! in_array($code, $right, true)) {
                return $code;
            }
        }
    }

    /**
     * The options a page handed to the passkey script, from its form's data-options attribute.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @return array<array-key, mixed>
     */
    protected function passkeyOptionsOn(TestResponse $page): array
    {
        $this->assertSame(1, preg_match('/data-options="([^"]+)"/', (string) $page->getContent(), $found), 'The page hands the script its options.');
        $options = json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES | ENT_HTML5), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($options);

        return $options;
    }

    /**
     * The set-up a set-up page's form was drawn for, from its hidden field.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    protected function setUpIdOn(TestResponse $page): string
    {
        $this->assertSame(1, preg_match('#<input type="hidden" name="setUp" value="([0-9a-f]{32})">#', (string) $page->getContent(), $found), 'The form names its set-up.');

        return $found[1] ?? '';
    }

    /**
     * Sign the browser in through the step: the password, then a code from the app.
     *
     * @param  array{person: Person, secret: string, recoveryCodes: list<string>}  $made  The person and their app.
     */
    protected function signInWithCode(array $made): SignInSession
    {
        $this->assertSame('/signIn/secondFactor', $this->pathOf($this->signInWithPassword($this->addressOf($made['person']))));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])])));
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);

        return $sessions[0];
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
     * Fail if any log line, any row this test stored where a secret could leak, or any of the pages given
     * holds one of the values. A value is looked for as a whole word, not inside a longer run of letters
     * and digits, so a six-digit code is not found by chance inside the hex of an audit entry's fingerprint.
     *
     * @param  list<string>  $values  The secrets and codes.
     * @param  list<string>  $pages  Bodies of pages.
     */
    protected function assertNowhere(array $values, array $pages = []): void
    {
        $everything = [(string) json_encode($this->log->entries()), ...$pages];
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

    /**
     * The step bound for the server.
     */
    protected function step(): SecondFactorStep
    {
        return $this->app->make(SecondFactorStep::class);
    }

    /**
     * The person's browsers' sign-in sessions that have not ended, newest last, read afresh each time.
     *
     * @phpstan-impure
     *
     * @param  Person  $person  The person.
     * @return list<SignInSession>
     */
    protected function sessionsOf(Person $person): array
    {
        return $this->openSessionsOf($person);
    }
}
