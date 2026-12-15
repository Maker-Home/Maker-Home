<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignInPages\LinkType;
use App\Services\SignInPages\SignInLinks;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Never logged or kept (docs/design.md LOG-3, SEC-20, SEC-32): a link's secret and a password passed on
 * through a frontend, right and wrong, are in no log line, no audit entry, no security event, no stored
 * log, no job, no answer and no browser's session; and where a collaborator fails with debug on and the
 * arguments of calls kept in traces, the password is in neither the answer nor the exception as it was
 * reported, nor its trace.
 */
final class NothingSecretKeptTest extends FrontendSignInLinksTestCase
{
    public function test_secrets_passed_on_right_and_wrong_are_kept_nowhere(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $address = $this->addressOf($person);
        $signInSecret = $this->linkFor($address, 'signIn', SignInPagesNotices::SIGN_IN_LINK);
        $resetSecret = $this->linkFor($address, 'passwordReset', SignInPagesNotices::RESET_LINK);
        $wrongSecret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $short = 'sh'.bin2hex(random_bytes(2));
        $chosen = 'a chosen password '.bin2hex(random_bytes(6));
        $again = 'a second password '.bin2hex(random_bytes(6));

        $answers = [$this->pass('openedLinks', ['secret' => $wrongSecret])];
        $opened = $this->pass('openedLinks', ['secret' => $signInSecret]);
        $pressed = $this->press($this->handleOf($opened));
        $reset = $this->pass('openedLinks', ['secret' => $resetSecret]);
        $refused = $this->pass('newPasswords', ['password' => $short], $this->handleOf($reset));
        $set = $this->pass('newPasswords', ['password' => $chosen], $this->handleOf($refused));
        $setAgain = $this->pass('newPasswords', ['password' => $again], $this->handleOf($refused));
        array_push($answers, $opened, $pressed, $reset, $refused, $set, $setAgain);

        $refused->assertStatus(400);
        $set->assertStatus(200);
        $setAgain->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $pages = array_map(static fn (TestResponse $response): string => (string) $response->getContent().json_encode($response->headers->all()), $answers);
        foreach ($answers as $response) {
            // A refused call on a new browser keeps no session and is answered no handle: there is none to read.
            $handle = $response->headers->get(FirstPartyCall::HANDLE_HEADER);
            if (is_string($handle)) {
                $pages[] = (string) json_encode($this->handleValues($handle));
            }
        }
        $pages[] = (string) json_encode(DB::table('laravel_sessions')->get());
        $this->assertNowhere([$signInSecret, $resetSecret, $wrongSecret, $short, $chosen, $again], $pages);
    }

    public function test_the_secrets_of_links_that_confirm_or_undo_opened_and_pressed_are_kept_nowhere(): void
    {
        $person = $this->people->withSignIn();
        $old = $this->addressOf($person);
        $confirming = $this->confirmingLink($person, 'kept-nowhere-'.bin2hex(random_bytes(4)).'@example.org', true);
        $opened = $this->pass('openedLinks', ['secret' => $confirming]);
        $confirmed = $this->pass('signInAddressConfirmations', null, $this->handleOf($opened));
        $this->workQueue();
        $undo = self::secretOf((string) ($this->notifier->to(SignInPagesNotices::UNDO_LINK, $old)[0]->secrets['link'] ?? ''));
        $undoOpened = $this->pass('openedLinks', ['secret' => $undo]);
        $undone = $this->pass('signInAddressUndos', null, $this->handleOf($undoOpened));
        [, $forMessages] = $this->typedAddress($person);
        $messagesOpened = $this->pass('openedLinks', ['secret' => $forMessages]);
        $messagesConfirmed = $this->pass('messageAddressConfirmations', null, $this->handleOf($messagesOpened));
        $answers = [$opened, $confirmed, $undoOpened, $undone, $messagesOpened, $messagesConfirmed];

        $confirmed->assertStatus(204);
        $undone->assertStatus(204);
        $messagesConfirmed->assertStatus(204);
        $pages = array_map(static fn (TestResponse $response): string => (string) $response->getContent().json_encode($response->headers->all()), $answers);
        foreach ($answers as $response) {
            $handle = $response->headers->get(FirstPartyCall::HANDLE_HEADER);
            if (is_string($handle)) {
                $pages[] = (string) json_encode($this->handleValues($handle));
            }
        }
        $pages[] = (string) json_encode(DB::table('laravel_sessions')->get());
        $this->assertNowhere([$confirming, $undo, $forMessages], $pages);
    }

    public function test_a_password_passed_on_when_a_collaborator_fails_with_debug_on_is_in_no_answer_and_no_report(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
        $handle = $this->opened(self::secretOf($issued->url));
        $password = 'a password typed before a failure '.bin2hex(random_bytes(6));
        $this->app->make('config')->set('app.debug', true);
        $this->swap(SecondFactorStep::class, new BrokenSecondFactorStep);
        $ignoredArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            $failed = $this->pass('newPasswords', ['password' => $password], $handle);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoredArgs);
        }

        $failed->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $reported = [];
        foreach ($this->log->entries() as $entry) {
            $exception = $entry['context']['exception'] ?? null;
            if ($exception instanceof \Throwable) {
                $reported[] = $exception->getMessage().$exception->getTraceAsString().self::argumentsOf($exception);
            }
        }
        $this->assertNotSame([], $reported, 'The failure was reported.');
        $this->assertStringContainsString(BrokenSecondFactorStep::FAILURE, implode('', $reported));
        $this->assertStringContainsString('SensitiveParameterValue', implode('', $reported), 'The trace keeps arguments, and the password\'s is hidden.');
        $this->assertNowhere([$password], [...$reported, (string) $failed->getContent(), (string) json_encode($this->handleValues($handle))]);
    }

    /**
     * The text of every argument of every call of the server's own code in an exception's trace that is
     * text, or that hides a value: what a report that keeps arguments would show of it. The calls of the
     * test that sent the request, which hold its body, are not the server's.
     *
     * @param  \Throwable  $exception  The exception.
     */
    private static function argumentsOf(\Throwable $exception): string
    {
        $text = '';
        foreach ($exception->getTrace() as $frame) {
            if (! str_starts_with($frame['class'] ?? '', 'App\\')) {
                continue;
            }
            foreach ($frame['args'] ?? [] as $argument) {
                if (is_scalar($argument)) {
                    $text .= ' '.$argument;
                } elseif ($argument instanceof \SensitiveParameterValue) {
                    $text .= ' SensitiveParameterValue';
                }
            }
        }

        return $text;
    }
}
