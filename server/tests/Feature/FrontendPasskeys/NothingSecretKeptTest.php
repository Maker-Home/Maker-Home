<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendPasskeys;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\SecondFactorStates;
use App\Enums\Catalogue\HookName;
use App\Http\Resources\FrontendPasskeys\RegisteredPasskey;
use App\Models\SecondFactor\Passkey;
use App\Services\SecondFactor\SecondFactorService;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Nothing secret is kept along the way (docs/design.md LOG-3, SEC-19, API-13): a passkey's answer, and
 * the recovery codes answered once beside the passkey, are in no log line, no audit entry, no security
 * event, no hook's or job's row and no entry of the browser's session, whether the call is right, wrong,
 * or fails on a collaborator that throws; and the failure, reported with its arguments and with debug on,
 * shows neither.
 */
final class NothingSecretKeptTest extends FrontendPasskeysTestCase
{
    public function test_a_registration_right_and_wrong_keeps_neither_the_answer_nor_the_codes(): void
    {
        $browser = $this->signedInBrowser();
        $options = $this->optionsOf($this->beginSetUp($browser));
        $wrong = (new SoftwareAuthenticator('https://another.example.org'))->register($options);
        $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => $wrong], $browser['headers'])->assertStatus(400);
        $options = $this->optionsOf($this->beginSetUp($browser));
        $right = (new SoftwareAuthenticator($this->frontend->origin))->register($options);

        $registered = $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => $right], $browser['headers']);

        $registered->assertStatus(201);
        $codes = $registered->json('recoveryCodes');
        $this->assertIsArray($codes);
        $this->assertNowhere([...$this->answerValues($wrong), ...$this->answerValues($right), ...array_values(array_map(strval(...), $codes))], [$browser['handle']]);
    }

    public function test_a_registration_that_fails_on_a_collaborator_reports_neither_the_answer_nor_the_codes(): void
    {
        $browser = $this->signedInBrowser();
        $options = $this->optionsOf($this->beginSetUp($browser));
        $answer = (new SoftwareAuthenticator($this->frontend->origin))->register($options);
        $this->app->instance(HookAnnouncer::class, new class implements HookAnnouncer
        {
            /**
             * Fail, as a collaborator breaking in the middle of the change would.
             *
             * @param  HookName  $hook  The hook.
             * @param  array<string, mixed>  $about  What it is about.
             * @param  list<string>  $changedFields  The fields that changed.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function announce(HookName $hook, array $about, array $changedFields = []): void
            {
                throw new \RuntimeException('The announcer broke.');
            }
        });
        $this->app->forgetInstance(SecondFactorService::class);
        $this->app->forgetInstance(SecondFactorStates::class);
        $this->app->make('config')->set('app.debug', true);
        $ignored = ini_set('zend.exception_ignore_args', '0');

        try {
            $failed = $this->callOperation('POST', $this->passkeysPath($browser['person']), ['setUpId' => $this->setUpIdOf($browser), 'name' => 'Laptop', 'answer' => $answer], $browser['headers']);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }

        $failed->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $this->assertSame([], $this->factors->passkeysOf($browser['person']), 'Nothing is stored.');
        $reported = $this->reportedExceptions();
        $this->assertNotSame([], $reported, 'The failure is reported.');
        $texts = [(string) $failed->getContent()];
        foreach ($reported as $exception) {
            $texts[] = $exception->getMessage();
            foreach ($exception->getTrace() as $frame) {
                if (self::isTheTestsOwn($frame['class'] ?? '')) {
                    continue;
                }
                foreach ($frame['args'] ?? [] as $argument) {
                    $this->assertNotSame($answer, $argument, 'The answer is never an argument a trace shows.');
                    $texts[] = is_scalar($argument) ? (string) $argument : '';
                }
            }
        }
        $this->assertNowhere($this->answerValues($answer), [$browser['handle']], $texts);
    }

    public function test_a_failure_while_the_answer_is_made_shows_no_recovery_code_in_its_trace(): void
    {
        $person = $this->signedInBrowser()['person'];
        $codes = ['aaaaa-bbbbb-ccccc-ddddd', 'eeeee-fffff-ggggg-hhhhh'];
        $unsaved = new Passkey;
        $ignored = ini_set('zend.exception_ignore_args', '0');

        try {
            RegisteredPasskey::of($unsaved, true, $person, $codes);
            $this->fail('A passkey that was never stored cannot be answered.');
        } catch (\Throwable $thrown) {
            $failure = $thrown;
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }

        $frame = array_find($failure->getTrace(), static fn (array $frame): bool => ($frame['class'] ?? '') === RegisteredPasskey::class && $frame['function'] === 'of');
        $this->assertIsArray($frame, 'The trace holds the frame that makes the answer, with its arguments.');
        $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][3] ?? null, 'The codes are marked, so the trace holds them hidden.');
        $shown = [];
        foreach ($failure->getTrace() as $traced) {
            $arguments = $traced['args'] ?? [];
            array_walk_recursive($arguments, static function (mixed $argument) use (&$shown): void {
                $shown[] = is_scalar($argument) ? (string) $argument : '';
            });
        }
        $this->assertNowhere($codes, [], [implode("\n", $shown), $failure->getTraceAsString()]);
        $constructed = (new \ReflectionMethod(RegisteredPasskey::class, '__construct'))->getParameters()[1];
        $this->assertSame('recoveryCodes', $constructed->getName());
        $this->assertNotSame([], $constructed->getAttributes(\SensitiveParameter::class), 'The answer\'s own field of codes is marked too.');
    }

    /**
     * Whether a frame of a trace is the test's own call into the kernel, which holds the body it sends.
     *
     * @param  string  $class  The frame's class.
     */
    private static function isTheTestsOwn(string $class): bool
    {
        return str_starts_with($class, 'Tests\\') || str_starts_with($class, 'Illuminate\\Foundation\\Testing\\') || str_starts_with($class, 'PHPUnit\\');
    }

    /**
     * The exceptions the log was handed as reported.
     *
     * @return list<\Throwable>
     */
    private function reportedExceptions(): array
    {
        $found = [];
        foreach ($this->log->entries() as $entry) {
            $exception = $entry['context']['exception'] ?? null;
            if ($exception instanceof \Throwable) {
                $found[] = $exception;
            }
        }

        return $found;
    }
}
