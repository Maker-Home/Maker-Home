<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInFactor;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SecondFactor\SecondFactorSettings;
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesNotices;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second factor in a sign-in (docs/design.md SEC-2, API-13, API-14, D117): a person who has one is not
 * signed in by their password or an emailed link alone. The browser is sent to the step, no sign-in session
 * exists and no code goes back to a client until the second factor is given; a code from the app, a
 * recovery code (once) and a passkey each finish it; a wrong answer is counted against the person and,
 * past the limit, every answer for them waits; and the step cannot be skipped by going straight on.
 */
final class SignInStepTest extends SecondFactorPagesTestCase
{
    public function test_the_step_of_the_second_factors_pages_is_what_is_bound(): void
    {
        $this->assertInstanceOf(SecondFactorPagesStep::class, $this->app->make(SecondFactorStep::class));
    }

    public function test_a_password_alone_signs_nobody_in_and_a_code_from_the_app_finishes_the_sign_in(): void
    {
        $made = $this->withAuthenticator();

        $sent = $this->signInWithPassword($this->addressOf($made['person']));

        $this->assertSame('/signIn/secondFactor', $this->pathOf($sent));
        $this->assertSame([], $this->sessionsOf($made['person']), 'No sign-in session exists before the second factor.');
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/security')), 'The browser is not signed in.');
        $page = $this->browse('GET', '/signIn/secondFactor');
        $page->assertStatus(200)->assertSee('With a code from your authenticator app')->assertSee('With a recovery code')->assertDontSee('With your passkey');
        $this->assertStringNotContainsString('<script', (string) $page->getContent(), 'A page with no passkey offered loads no script.');

        $wrong = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->wrongCode($made['secret'])]);
        $this->assertSame('/signIn/secondFactor', $this->pathOf($wrong));
        $this->follow($wrong)->assertSee('That code is not right');
        $this->assertSame([], $this->sessionsOf($made['person']));

        $signedIn = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);

        $this->assertSame('/signIn/security', $this->pathOf($signedIn));
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->password_proven_at);
        $this->assertNotNull($sessions[0]->authenticator_code_proven_at);
        $this->follow($signedIn)->assertStatus(200)->assertSee($made['person']->display_name);
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/secondFactor')), 'Once finished, the step has nothing to finish.');
    }

    public function test_no_code_goes_back_to_a_client_until_the_second_factor_is_given(): void
    {
        $made = $this->withAuthenticator();
        $client = $this->callers->client();
        $verifier = Str::random(64);
        $authorize = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-of-the-sample-client',
            'scope' => 'everything',
        ]);

        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', $authorize)));
        $this->assertSame('/signIn/secondFactor', $this->pathOf($this->signInWithPassword($this->addressOf($made['person']))));
        $skipped = $this->browse('GET', $authorize);

        $this->assertSame('/signIn', $this->pathOf($skipped), 'Going straight back to the authorization address returns no code.');
        $this->assertStringNotContainsString('code=', (string) $skipped->headers->get('Location'));
        $back = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);
        $this->assertSame('/oauth/authorize', parse_url($this->pathOf($back), PHP_URL_PATH));
        $returned = $this->follow($back);
        $returned->assertStatus(302);
        $location = (string) $returned->headers->get('Location');
        $this->assertStringStartsWith($client['returnAddress'].'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertIsString($query['code'] ?? null);
    }

    public function test_an_emailed_link_alone_signs_nobody_in(): void
    {
        $made = $this->withAuthenticator();
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($made['person'])]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($made['person'])));

        $pressed = $this->browse('POST', '/signIn/emailedLink');

        $this->assertSame('/signIn/secondFactor', $this->pathOf($pressed));
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->emailed_link_proven_at);
        $this->assertNull($sessions[0]->password_proven_at);
    }

    public function test_a_recovery_code_finishes_a_sign_in_once(): void
    {
        $made = $this->withAuthenticator();
        $code = $made['recoveryCodes'][0];

        $this->signInWithPassword($this->addressOf($made['person']));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/recoveryCode', ['code' => strtoupper($code)])));
        $this->browse('POST', '/signIn/signOut');
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->signInWithPassword($this->addressOf($made['person']));
        $again = $this->browse('POST', '/signIn/secondFactor/recoveryCode', ['code' => $code]);

        $this->assertSame('/signIn/secondFactor', $this->pathOf($again));
        $this->follow($again)->assertSee('That recovery code is not right, or was used already.');
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->assertSame(9, $this->factors->unusedRecoveryCodes($made['person']));
        $this->assertNowhere($made['recoveryCodes']);
    }

    public function test_a_passkey_finishes_a_sign_in_and_its_challenge_is_answered_once(): void
    {
        $made = $this->withPasskey();

        $this->signInWithPassword($this->addressOf($made['person']));
        $page = $this->browse('GET', '/signIn/secondFactor');
        $page->assertStatus(200)->assertSee('With your passkey or security key')->assertSee('/assets/signIn/passkey.js')->assertDontSee('With a code from your authenticator app');
        $answer = $made['device']->answer($this->passkeyOptionsOn($page));

        $signedIn = $this->browse('POST', '/signIn/secondFactor/passkey', ['answer' => $answer]);

        $this->assertSame('/signIn/security', $this->pathOf($signedIn));
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->passkey_proven_at);
    }

    public function test_an_answer_replayed_against_a_new_challenge_or_with_its_own_challenge_put_back_signs_nobody_in(): void
    {
        $made = $this->withPasskey();
        $this->signInWithPassword($this->addressOf($made['person']));
        $first = $this->browse('GET', '/signIn/secondFactor');
        $kept = data_get($this->sessionValues(), 'secondFactorPages.ceremony.signIn');
        $this->assertIsString($kept);
        $answer = $made['device']->answer($this->passkeyOptionsOn($first));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/passkey', ['answer' => $answer])));
        $this->browse('POST', '/signIn/signOut');
        $this->signInWithPassword($this->addressOf($made['person']));

        $this->browse('GET', '/signIn/secondFactor');
        $againstNew = $this->browse('POST', '/signIn/secondFactor/passkey', ['answer' => $answer]);

        $this->assertSame('/signIn/secondFactor', $this->pathOf($againstNew), 'The old answer does not answer the challenge the page made since.');
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->putInBrowser('secondFactorPages.ceremony.signIn', $kept);
        $withItsOwn = $this->browse('POST', '/signIn/secondFactor/passkey', ['answer' => $answer]);
        $this->assertSame('/signIn/secondFactor', $this->pathOf($withItsOwn), 'A challenge answered once is not answered again, even with its options put back.');
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_right_code_pressed_twice_leaves_one_sign_in_session_and_sends_both_presses_on_alike(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $code = $this->nextCode($made['secret']);

        $oldCookie = $this->cookie;

        $first = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $code]);
        $newCookie = $this->cookie;
        $this->cookie = $oldCookie;
        $second = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $code]);
        $this->cookie = $newCookie;
        $third = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $code]);

        $this->assertNotSame($oldCookie, $newCookie, 'The first press gave the browser a new session id.');
        $this->assertSame('/signIn/security', $this->pathOf($first));
        $this->assertSame('/signIn/security', $this->pathOf($second), 'A press that crossed the first, with the old cookie, is sent where the first went.');
        $this->assertSame('/signIn/security', $this->pathOf($third), 'And so is one with the new cookie.');
        $this->assertCount(1, $this->sessionsOf($made['person']));
        $this->assertSame([], $this->log->messages('warning'), 'No press was taken for a wrong answer.');
        $this->browse('GET', '/signIn/security')->assertStatus(200);
        $this->travel(SecondPress::SECONDS + 1)->seconds();
        $this->assertSame('/signIn', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $code])), 'Later it is no answer to a sign-in.');
        $this->assertCount(1, $this->sessionsOf($made['person']));
    }

    public function test_the_old_session_id_with_another_answer_holds_no_sign_in_after_a_right_press(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $oldCookie = $this->cookie;
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])])));

        $this->cookie = $oldCookie;
        $other = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->wrongCode($made['secret'])]);

        $this->assertSame('/signIn', $this->pathOf($other), 'Only the same answer arriving twice finds the first press\'s note.');
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/security')), 'The old cookie holds no sign-in session.');
        $this->assertCount(1, $this->sessionsOf($made['person']));
    }

    public function test_with_the_old_cookie_a_wrong_code_ends_the_note_so_the_right_code_then_holds_no_sign_in(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $oldCookie = $this->cookie;
        $code = $this->nextCode($made['secret']);
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $code])));
        $newCookie = $this->cookie;
        $badBefore = DB::table('security_events')->where('type', 'badCredential')->sum('count');

        $this->cookie = $oldCookie;
        $this->assertSame('/signIn', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->wrongCode($made['secret'])])));
        $right = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $code]);

        $this->assertSame('/signIn', $this->pathOf($right), 'One wrong answer ends the seconds in which the first press\'s answer signs in again.');
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/security')), 'The old cookie holds no sign-in session.');
        $this->assertSame((int) $badBefore + 1, (int) DB::table('security_events')->where('type', 'badCredential')->sum('count'), 'The wrong answer is counted.');
        $this->cookie = $newCookie;
        $this->browse('GET', '/signIn/security')->assertStatus(200);
        $this->assertCount(1, $this->sessionsOf($made['person']));
    }

    public function test_a_sign_in_whose_new_device_cannot_be_announced_leaves_no_session_and_no_note(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $this->swap(HookAnnouncer::class, new class implements HookAnnouncer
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
        $oldCookie = $this->cookie;
        $code = $this->nextCode($made['secret']);

        $this->browse('POST', '/signIn/secondFactor/code', ['code' => $code])->assertStatus(500);

        $this->assertSame([], $this->sessionsOf($made['person']), 'The session, the end of the one before and the announcement are one change.');
        $this->cookie = $oldCookie;
        $this->assertNotSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $code])), 'No note was left by a press that failed.');
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_the_step_tells_a_person_who_lost_their_factor_what_to_do_and_lets_them_start_again(): void
    {
        $made = $this->withPasskey();
        $this->signInWithPassword($this->addressOf($made['person']));

        $page = $this->browse('GET', '/signIn/secondFactor');

        $page->assertSee('ask an admin of the organization to reset your second factor');
        $this->assertSame('A passkey or security key needs JavaScript enabled in this browser. A code from an authenticator app or a recovery code works without them.', trim($this->textOf($page, 'passkey-needs-script')));
        $this->assertSame(1, preg_match('#<script src="/assets/signIn/passkey\.js\?v=([0-9]+)" defer></script>#', (string) $page->getContent(), $version), 'The script\'s address carries its file\'s modification time.');
        $this->assertSame((string) filemtime(public_path('assets/signIn/passkey.js')), $version[1] ?? null);
        $stopped = $this->browse('POST', '/signIn/secondFactor/startAgain');
        $this->assertSame('/signIn', $this->pathOf($stopped));
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/secondFactor')), 'The sign-in in progress is gone.');
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_sign_in_in_progress_whose_person_is_suspended_merged_or_reset_meanwhile_signs_nobody_in(): void
    {
        foreach (['suspended', 'merged', 'reset'] as $meanwhile) {
            $made = $this->withAuthenticator();
            $this->cookie = null;
            $this->signInWithPassword($this->addressOf($made['person']));
            $other = $this->people->withSignIn();
            match ($meanwhile) {
                'suspended' => $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($made['person'], 'Sample suspension.', ActedBy::person($this->people->person(50)))),
                'merged' => DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($other, $made['person'], $other)),
                'reset' => $this->assertTrue($this->factors->reset($made['person'], ActedBy::person($other))),
            };

            $answered = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);

            $this->assertSame('/signIn', $this->pathOf($answered), $meanwhile);
            $this->assertSame([], $this->sessionsOf($made['person']), $meanwhile);
            $this->assertSame([], $this->sessionsOf($other), $meanwhile);
        }
    }

    public function test_a_person_with_a_passkey_and_an_app_is_offered_both_and_either_signs_them_in(): void
    {
        $made = $this->withPasskey();
        $app = $this->withAuthenticator($made['person']);
        $this->signInWithPassword($this->addressOf($made['person']));

        $page = $this->browse('GET', '/signIn/secondFactor');

        $page->assertSee('With your passkey or security key')->assertSee('With a code from your authenticator app')->assertSee('With a recovery code');
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($app['secret'])])));
        $this->browse('POST', '/signIn/signOut');
        $this->signInWithPassword($this->addressOf($made['person']));
        $step = $this->browse('GET', '/signIn/secondFactor');
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/passkey', ['answer' => $made['device']->answer($this->passkeyOptionsOn($step))])));
    }

    /**
     * The text of the one element with a test id on a page.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $testId  The test id.
     */
    private function textOf(TestResponse $page, string $testId): string
    {
        $this->assertSame(1, preg_match('#data-testid="'.preg_quote($testId, '#').'"[^>]*>(.*?)</#s', (string) $page->getContent(), $found), $testId);

        return html_entity_decode($found[1] ?? '', ENT_QUOTES | ENT_HTML5);
    }

    /**
     * Put a value in the browser's session, as a page of an earlier request might have left it.
     *
     * @param  string  $key  Where.
     * @param  string  $value  What.
     */
    private function putInBrowser(string $key, string $value): void
    {
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $store = $this->app->make('session')->driver();
        $store->setId((string) $this->cookie);
        $store->start();
        $store->put($key, $value);
        $store->save();
    }

    public function test_wrong_answers_are_counted_against_the_person_and_past_the_limit_every_answer_waits(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));

        $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->wrongCode($made['secret'])]);
        $this->browserAddress = '2001:db8:21:'.bin2hex(random_bytes(2)).'::9';
        $this->browse('POST', '/signIn/secondFactor/recoveryCode', ['code' => 'aaaaa-aaaaa-aaaaa-aaaaa']);
        $over = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);

        $this->assertSame('/signIn/secondFactor', $this->pathOf($over), 'A right code past the limit is not checked, from any address.');
        $this->follow($over)->assertStatus(200)->assertSee('Too many');
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->travel(61)->seconds();
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])])), 'The person is slowed, never locked out.');
    }

    public function test_the_step_cannot_be_reached_without_a_first_factor_and_a_sign_in_in_progress_runs_out(): void
    {
        $made = $this->withAuthenticator();

        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/secondFactor')));
        $this->assertSame('/signIn', $this->pathOf($this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])])));
        $this->assertSame([], $this->sessionsOf($made['person']));

        $this->signInWithPassword($this->addressOf($made['person']));
        $this->travel(SecondFactorPagesStep::SIGN_IN_WAITS_SECONDS + 1)->seconds();
        $late = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);

        $this->assertSame('/signIn', $this->pathOf($late));
        $this->follow($late)->assertSee('That sign-in has expired.');
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_finish_takes_only_a_second_factor_and_a_person_with_none_needs_no_step(): void
    {
        $made = $this->withAuthenticator();
        $none = $this->people->withSignIn();
        $step = $this->step();
        $now = CarbonImmutable::now();

        $this->assertSame('/signIn/secondFactor', $step->getSignInStep(new SignInInProgress($made['person']->publicId(), SignInFactor::Password, $now)));
        $this->assertNull($step->getSignInStep(new SignInInProgress($none->publicId(), SignInFactor::Password, $now)));
        $this->expectException(\LogicException::class);
        $step->finishSignIn(new SignInInProgress($made['person']->publicId(), SignInFactor::Password, $now), SignInFactor::EmailedLink, CallerFixture::DEVICE, CallerFixture::ADDRESS);
    }
}
