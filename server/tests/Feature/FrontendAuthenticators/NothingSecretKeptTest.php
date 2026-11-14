<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendAuthenticators;

use App\Services\SecondFactor\SecondFactorService;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Tests\Support\FrontendAuthenticators\FailingCodeChecker;

/**
 * What the tag's secrets leave behind (docs/design.md LOG-3, SEC-2, SEC-19): an app's new secret, the
 * codes typed to confirm it, right and wrong, and the recovery codes answered are in no log line, no
 * exception as reported, no audit entry, no security event, no hook, no job, no kept answer and, once the
 * set-up is confirmed, not in the browser's session either; and none is in the answer to a failure, with
 * debug on as off.
 */
final class NothingSecretKeptTest extends FrontendAuthenticatorsTestCase
{
    public function test_no_secret_of_a_set_up_or_of_new_codes_is_kept_or_logged(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $secret = str_replace(' ', '', (string) $begun->json('secret'));
        $right = $this->codeFor($secret);
        $wrong = $right === '000000' ? '111111' : '000000';
        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $wrong])->assertStatus(400);
        $confirmed = $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $right]);
        $confirmed->assertStatus(201);
        $made = $this->as('POST', $this->of($person, 'recoveryCodeSets'), $as);
        $made->assertStatus(201);
        $read = $this->as('GET', $this->of($person, 'secondFactors'), $as);

        $this->assertNotSame([], $this->log->entries(), 'The calls were logged; this test reads what they wrote.');
        $this->assertNowhere(
            array_values([$secret, $wrong, $right, ...array_map(strval(...), (array) $confirmed->json('recoveryCodes')), ...array_map(strval(...), (array) $made->json('codes'))]),
            [$as['handle']],
            [(string) $read->getContent()],
        );
    }

    public function test_a_code_checker_that_fails_leaves_neither_the_code_nor_the_secret_behind(): void
    {
        $this->assertFailureKeepsNothing(false);
    }

    public function test_with_debug_on_the_answer_to_a_failure_carries_neither_the_code_nor_the_secret(): void
    {
        $this->assertFailureKeepsNothing(true);
    }

    /**
     * Confirm a set-up while the code checker fails, and assert what is left behind.
     *
     * @param  bool  $debug  Whether the server runs with debug on.
     */
    private function assertFailureKeepsNothing(bool $debug): void
    {
        $this->app->make('config')->set('app.debug', $debug);
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $secret = str_replace(' ', '', (string) $begun->json('secret'));
        $code = $this->codeFor($secret);
        $this->app->instance(TwoFactorAuthenticationProvider::class, new FailingCodeChecker($this->app->make(TwoFactorAuthenticationProvider::class)));
        $this->app->forgetInstance(SecondFactorService::class);

        $failed = $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $code]);

        $failed->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $reported = array_filter($this->log->entries(), static fn (array $entry): bool => ($entry['context']['exception'] ?? null) instanceof \RuntimeException);
        $this->assertNotSame([], $reported, 'The failure was reported; this test reads the report.');
        $this->assertSame([], $this->factors->authenticatorsOf($person));
        $this->assertNowhere([$secret, $code], [], [(string) $failed->getContent()]);
    }
}
