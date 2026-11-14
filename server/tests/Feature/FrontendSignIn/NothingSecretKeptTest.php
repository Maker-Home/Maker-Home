<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FrontendSignIn\ThrowingHasher;

/**
 * Nothing secret of a sign-in through a first-party frontend is kept or shown (docs/design.md LOG-3,
 * SEC-19, API-13): the password typed, right or wrong, and the one-time code answered are in no log line,
 * no audit entry, no security event, no hook, no job, no browser's session and no idempotency answer; nor
 * in an exception reported when a collaborator fails in the middle of the check, nor in the answer to that
 * failure, with the framework's debugging on.
 */
final class NothingSecretKeptTest extends FrontendSignInTestCase
{
    public function test_a_right_and_a_wrong_password_and_the_code_are_kept_nowhere(): void
    {
        $person = $this->people->withSignIn();
        $right = 'the right password of '.$person->public_id;
        $wrong = 'a wrong password of '.$person->public_id;
        $this->givePassword($person, $right);
        $answers = [];

        $answers[] = $this->signIn($this->addressOf($person), $wrong);
        $answers[] = $signedIn = $this->signIn($this->addressOf($person), $right);
        $asked = $this->askCode($this->handleOf($signedIn));
        $answers[] = $asked['response'];
        $code = (string) $asked['response']->json('code');
        $this->assertNotSame('', $code);
        $answers[] = $this->signOut($this->handleOf($signedIn));

        $this->assertNowhere([$right, $wrong, $code]);
        $this->assertNotInSessionsOrKeptAnswers([$right, $wrong, $code]);
        $this->assertNotInAnswers([$right, $wrong], $answers);
    }

    public function test_a_failure_in_the_middle_of_the_check_reports_no_password_with_debugging_on(): void
    {
        $person = $this->people->withSignIn();
        $password = 'a password that meets a failure '.$person->public_id;
        $this->givePassword($person, $password);
        $this->app->make('config')->set('app.debug', true);
        $this->app->instance(Hasher::class, new ThrowingHasher($this->app->make('hash')->driver()));

        $failed = $this->signIn($this->addressOf($person), $password);

        $failed->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $reported = [];
        foreach ($this->log->entries() as $entry) {
            foreach ($entry['context'] as $value) {
                if ($value instanceof \Throwable) {
                    $reported[] = (string) $value;
                }
            }
        }
        $this->assertNotSame([], $reported, 'The failure is reported.');
        foreach ($reported as $report) {
            $this->assertStringNotContainsString($password, $report);
        }
        $this->assertNowhere([$password]);
        $this->assertNotInSessionsOrKeptAnswers([$password]);
        $this->assertNotInAnswers([$password], [$failed]);
    }

    /**
     * Fail if a browser's session as the store keeps it, or a kept idempotency answer, holds one of the values.
     *
     * @param  list<string>  $values  The secrets.
     */
    private function assertNotInSessionsOrKeptAnswers(array $values): void
    {
        $kept = [(string) json_encode(DB::table('idempotency_keys')->get())];
        foreach (DB::table('sessions')->pluck('payload') as $payload) {
            $kept[] = (string) base64_decode((string) $payload, true);
        }
        foreach ($values as $value) {
            foreach ($kept as $text) {
                $this->assertStringNotContainsString($value, $text);
            }
        }
    }

    /**
     * Fail if an answer, its body or a header of it, carries one of the values.
     *
     * @param  list<string>  $values  The secrets.
     * @param  list<TestResponse<Response>>  $answers  The answers.
     */
    private function assertNotInAnswers(array $values, array $answers): void
    {
        foreach ($answers as $answer) {
            $text = (string) $answer->getContent().json_encode($answer->headers->all());
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, $text);
            }
        }
    }
}
