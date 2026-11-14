<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorAgain;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use Illuminate\Testing\TestResponse;
use Tests\Support\FrontendSecondFactorAgain\ThrowingSecondFactorChecks;

/**
 * What a person types to give their second factor again on a first-party frontend is kept nowhere
 * (docs/design.md LOG-3, SEC-19, SEC-62): a code or a recovery code, right or wrong, is in no log line,
 * no exception as reported with its trace, no audit entry, no security event, no kept idempotency answer,
 * no job's payload, no browser's session and no answer, also when a collaborator fails with the code in
 * hand and when the server runs with debug on.
 */
final class NothingSecretKeptTest extends AgainTestCase
{
    public function test_a_right_code_a_wrong_one_and_a_wrong_recovery_code_are_kept_nowhere(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();
        $wrong = $this->wrongCode($browser['secret']);
        $right = $this->nextCode($browser['secret']);
        $wrongRecovery = 'zzzzz-yyyyy-xxxxx-wwwww';

        $answers = [
            $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $wrong])->assertStatus(400),
            $this->give($browser, ['way' => 'recoveryCode', 'answer' => $wrongRecovery])->assertStatus(400),
            $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $right])->assertStatus(204),
        ];

        $this->assertNotSame([], $this->log->entries(), 'The calls were logged, and the log is searched.');
        $this->assertNowhere([$wrong, $right, $wrongRecovery, $browser['secret']], array_map(static fn (TestResponse $answer): string => (string) $answer->getContent(), $answers));
    }

    public function test_a_used_recovery_code_is_kept_nowhere(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();
        $code = $browser['recoveryCodes'][0];

        $given = $this->give($browser, ['way' => 'recoveryCode', 'answer' => $code])->assertStatus(204);
        $again = $this->give($browser, ['way' => 'recoveryCode', 'answer' => strtoupper($code)]);

        $this->assertNowhere([$code, strtoupper($code)], [(string) $given->getContent(), (string) $again->getContent()]);
    }

    public function test_a_failure_with_the_code_in_hand_reports_no_code_with_debug_on_or_off(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();
        $this->app->instance(SecondFactorChecks::class, new ThrowingSecondFactorChecks($this->app->make(SecondFactorChecks::class)));
        $this->app->forgetInstance(SecondFactorPagesStep::class);
        $code = $this->nextCode($browser['secret']);
        $recovery = $browser['recoveryCodes'][0];

        $failed = $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $code]);
        $this->app->make('config')->set('app.debug', true);
        $failedLoudly = $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $code]);
        $failedRecovery = $this->give($browser, ['way' => 'recoveryCode', 'answer' => $recovery]);

        foreach ([$failed, $failedLoudly, $failedRecovery] as $answer) {
            $answer->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        }
        $reported = array_filter($this->log->entries(), static fn (array $entry): bool => ($entry['context']['exception'] ?? null) instanceof \RuntimeException);
        $this->assertCount(3, $reported, 'Each failure is reported with its exception, which is searched.');
        $this->assertNowhere([$code, $recovery], [(string) $failed->getContent(), (string) $failedLoudly->getContent(), (string) $failedRecovery->getContent()]);
    }
}
