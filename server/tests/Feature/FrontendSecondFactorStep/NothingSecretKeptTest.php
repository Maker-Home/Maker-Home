<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Contracts\HookAnnouncer;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\Catalogue\HookName;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SignInPages\Passwords;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;

/**
 * No answer to the step is kept anywhere on the way (docs/design.md LOG-3, SEC-19, section 7 of the
 * plan): a code, a recovery code and a passkey's answer, right and wrong, and a code or a passkey's
 * answer whose check or sign-in fails on a collaborator that throws, with debug off and on, are in no log
 * line, no exception as reported with its trace and every argument kept in it, no stored log line, no
 * audit entry, no security event, no hook, no job, no kept idempotency answer, no browser session's entry
 * as the store would read it, decrypted, and no answer.
 */
final class NothingSecretKeptTest extends FrontendSecondFactorStepTestCase
{
    /** The tables a secret could reach. */
    private const array TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'security_events', 'jobs', 'idempotency_keys'];

    /** @var array<string, int> Each table's highest id when the test began. */
    private array $before = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
    }

    public function test_codes_and_recovery_codes_right_and_wrong_are_kept_nowhere(): void
    {
        $made = $this->withAuthenticator();
        $wrong = $this->wrongCode($made['secret']);
        $right = $this->nextCode($made['secret']);
        $wrongRecovery = 'abcd-efgh-ijkl';
        $handle = $this->passwordGiven($made['person']);
        $answers = [
            $this->answer($handle, 'authenticatorCode', $wrong),
            $this->answer($handle, 'recoveryCode', $wrongRecovery),
            $this->answer($handle, 'authenticatorCode', $right),
        ];
        $answers[] = $this->answer($this->passwordGiven($made['person']), 'recoveryCode', $made['recoveryCodes'][0]);

        $this->assertSame([400, 400, 200, 200], array_map(static fn (TestResponse $answer): int => $answer->getStatusCode(), $answers));
        $this->assertNowhere([$wrong, $right, $wrongRecovery, $made['recoveryCodes'][0]], $answers);
    }

    public function test_a_passkeys_answer_is_kept_nowhere(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(Passwords::class)->set($person, self::PASSWORD);
        $key = $this->passkeyAt($person, $this->frontend->origin);
        $handle = $this->passwordGiven($person);
        $answer = $key['device']->answer((array) $this->begin($handle)->json('passkeyOptions'));
        $signature = (string) json_decode($answer, true, 512, JSON_THROW_ON_ERROR)['response']['signature'];

        $answered = $this->answer($handle, 'passkeyOrSecurityKey', $answer);

        $answered->assertStatus(200);
        $this->assertNowhere([$signature], [$answered]);
    }

    public function test_a_right_code_whose_sign_in_fails_on_a_collaborator_is_kept_nowhere_with_debug_off_or_on(): void
    {
        foreach ([false, true] as $debug) {
            $this->app->make('config')->set('app.debug', $debug);
            $made = $this->withAuthenticator();
            $code = $this->nextCode($made['secret']);
            $handle = $this->passwordGiven($made['person']);
            $this->app->instance(HookAnnouncer::class, new class implements HookAnnouncer
            {
                /**
                 * Fail to announce a new device.
                 *
                 * @param  HookName  $hook  What happened.
                 * @param  array<string, string|int|bool|null>  $about  What it is about.
                 * @param  list<string>  $changedFields  The fields that changed.
                 *
                 * @throws \RuntimeException For a new device.
                 */
                #[\Override]
                public function announce(HookName $hook, array $about, array $changedFields = []): void
                {
                    if ($hook === HookName::SignInNewDevice) {
                        throw new \RuntimeException('The outbox could not be written.');
                    }
                }
            });

            $answered = $this->withArgumentsInTraces(fn (): TestResponse => $this->answer($handle, 'authenticatorCode', $code));

            $answered->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
            $this->assertSame([], $this->sessionsOf($made['person']), 'Nothing of the sign-in stands.');
            $this->assertStringContainsString('SensitiveParameterValue', $this->reportedArguments(), 'The trace keeps arguments, and the code\'s is hidden.');
            $this->assertNowhere([$code], [$answered]);
            $this->app->instance(HookAnnouncer::class, $this->hooks);
        }
    }

    public function test_a_passkeys_answer_whose_check_fails_on_a_collaborator_is_kept_nowhere_with_arguments_in_traces(): void
    {
        $this->app->make('config')->set('app.debug', true);
        $person = $this->people->withSignIn();
        $this->app->make(Passwords::class)->set($person, self::PASSWORD);
        $key = $this->passkeyAt($person, $this->frontend->origin);
        $handle = $this->passwordGiven($person);
        $answer = $key['device']->answer((array) $this->begin($handle)->json('passkeyOptions'));
        $signature = (string) json_decode($answer, true, 512, JSON_THROW_ON_ERROR)['response']['signature'];
        $this->begin($handle)->assertStatus(200);
        $this->app->instance(LoggerInterface::class, new class($this->log) extends AbstractLogger
        {
            /**
             * @param  MemoryLogger  $kept  Where every other line is kept.
             */
            public function __construct(private readonly MemoryLogger $kept) {}

            /**
             * Fail where the check writes that an answer's challenge no longer waits, and keep every other line.
             *
             * @param  string  $level  The level.
             * @param  string|\Stringable  $message  The message.
             * @param  array<string, mixed>  $context  The context.
             *
             * @throws \RuntimeException For the line of a challenge that no longer waits.
             */
            #[\Override]
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                if (str_starts_with((string) $message, 'Passkey answer to a challenge that no longer waits')) {
                    throw new \RuntimeException('The log could not be written.');
                }
                $this->kept->log($level, $message, $context);
            }
        });
        $this->app->forgetInstance(SecondFactorCheckService::class);
        $this->app->forgetInstance(SecondFactorChecks::class);

        $answered = $this->withArgumentsInTraces(fn (): TestResponse => $this->answer($handle, 'passkeyOrSecurityKey', $answer));

        $answered->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $this->assertSame([], $this->sessionsOf($person), 'Nothing of the sign-in stands.');
        $arguments = $this->reportedArguments();
        $this->assertStringContainsString('checkPasskey', $this->reportedTraces(), 'The failure is inside the check of the answer.');
        $this->assertStringContainsString('SensitiveParameterValue', $arguments, 'The trace keeps arguments, and the answer\'s is hidden.');
        $this->assertStringNotContainsString($signature, $arguments);
        $this->assertNowhere([$signature], [$answered]);
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    /**
     * The arguments of every call in every exception reported, in full, as a report that keeps them would
     * show them. Fails when nothing was reported.
     */
    private function reportedArguments(): string
    {
        $text = '';
        foreach ($this->reportedExceptions() as $exception) {
            $text .= self::traceArgumentText($exception);
        }

        return $text;
    }

    /**
     * The traces of every exception reported, as text. Fails when nothing was reported.
     */
    private function reportedTraces(): string
    {
        $text = '';
        foreach ($this->reportedExceptions() as $exception) {
            $text .= $exception->getTraceAsString();
        }

        return $text;
    }

    /**
     * Every exception the log was given. Fails when there is none.
     *
     * @return list<\Throwable>
     */
    private function reportedExceptions(): array
    {
        $reported = [];
        foreach ($this->log->entries() as $entry) {
            $exception = $entry['context']['exception'] ?? null;
            if ($exception instanceof \Throwable) {
                $reported[] = $exception;
            }
        }
        $this->assertNotSame([], $reported, 'The failure was reported.');

        return $reported;
    }

    /**
     * Fail if a value is in any log line, any exception reported with its trace and the arguments in it,
     * any row this test stored where a secret could reach, any browser session's entry, or any answer.
     * A value is looked for as a whole word, so a six-digit code is not found by chance inside hex.
     *
     * @param  list<string>  $values  The secrets.
     * @param  list<TestResponse<Response>>  $answers  The answers given.
     */
    private function assertNowhere(array $values, array $answers): void
    {
        $everything = [];
        foreach ($this->log->entries() as $entry) {
            $everything[] = $entry['message'];
            $everything[] = (string) json_encode($entry['context'], JSON_PARTIAL_OUTPUT_ON_ERROR);
            $exception = $entry['context']['exception'] ?? null;
            for (; $exception instanceof \Throwable; $exception = $exception->getPrevious()) {
                $everything[] = $exception->getMessage();
                $everything[] = $exception->getTraceAsString();
            }
            if (($entry['context']['exception'] ?? null) instanceof \Throwable) {
                $everything[] = self::traceArgumentText($entry['context']['exception']);
            }
        }
        foreach (self::TABLES as $table) {
            $everything[] = (string) json_encode(DB::table($table)->where('id', '>', $this->before[$table])->get());
        }
        array_push($everything, ...$this->sessionsHeld());
        foreach ($answers as $answer) {
            $everything[] = (string) $answer->getContent();
            $everything[] = (string) json_encode($answer->headers->all());
        }
        foreach ($values as $value) {
            $word = '/(?<![A-Za-z0-9])'.preg_quote($value, '/').'(?![A-Za-z0-9])/';
            foreach ($everything as $text) {
                $this->assertDoesNotMatchRegularExpression($word, $text, "The value {$value} is kept or shown.");
            }
        }
    }
}
