<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\Reauthentication;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\RateLimits\RateLimitSettings;

/**
 * The frontendReauthentication tag's operations as a first-party frontend's dialog calls them (docs/design.md SEC-59,
 * SEC-2, API-13, D200): a reauthentication begun says what is about to be done and the ways the person may answer,
 * and asked again while it waits answers the same reauthentication; it is given once, by the browser signed in to
 * the session that asked, and then counts for its action; a reauthentication of another person's is refused as one of nobody is; an
 * undeclared field is refused; no answer may be stored.
 */
final class ReauthenticationOperationsTest extends FrontendReauthenticationTestCase
{
    public function test_a_reauthentication_begun_says_what_is_about_to_be_done_offers_the_password_and_a_link_and_is_kept_by_nobody(): void
    {
        $browser = $this->browser();
        $this->settings->set('reauthenticationRequestSeconds', 600);

        $begun = $this->begin($browser);

        $this->assertSame('no-store', $begun->headers->get('Cache-Control'));
        $this->assertNull($begun->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('Register a client.', $begun->json('action'));
        $this->assertSame([], $begun->json('records'));
        $this->assertSame(['password', 'emailedLink'], $begun->json('ways'));
        $this->assertFalse($begun->json('passwordInUse'));
        $this->assertNull($begun->json('passkeyOptions'));
        $this->assertFalse($begun->json('elsewhere'));
        $this->assertSame(now()->utc()->addMinutes(10)->format('Y-m-d\TH:i'), substr((string) $begun->json('expiresAt'), 0, 16));
        $reauthentication = $this->reauthentication((string) $begun->json('id'));
        $this->assertSame($browser['session']->id, $reauthentication->sign_in_session_id);
        $this->assertNull($reauthentication->return_address, 'Asked for a dialog, it has no address to come back to.');
        $this->assertNull($reauthentication->state);
    }

    public function test_a_person_with_no_password_and_no_second_factor_is_offered_only_the_emailed_link(): void
    {
        $person = $this->people->withSignIn();
        $signedIn = $this->callers->signedIn($person, secondFactor: false);
        $browser = ['person' => $person, 'session' => $signedIn['session'], 'token' => $signedIn['headers'], 'handle' => $this->frontends->signedInHandle($this->frontend, $signedIn['session'])];

        $this->assertSame(['emailedLink'], $this->begin($browser)->json('ways'));
    }

    public function test_a_person_with_a_second_factor_is_offered_only_the_ways_that_are_one(): void
    {
        $browser = $this->browser(secondFactor: true);
        $this->recoveryCodes($browser['person']);

        $begun = $this->begin($browser);

        $this->assertSame(['authenticatorCode', 'recoveryCode'], $begun->json('ways'));
        $this->assertNull($begun->json('passkeyOptions'), 'No passkey of the frontend\'s address, no challenge.');
    }

    public function test_a_reauthentication_for_the_own_password_also_asks_the_password_in_use(): void
    {
        $browser = $this->browser(secondFactor: true);

        $this->assertTrue($this->begin($browser, 'changeOwnPassword', ['personId' => $browser['person']->public_id])->json('passwordInUse'));
    }

    public function test_begun_again_while_it_waits_a_reauthentication_answers_the_same_id_and_given_it_is_begun_anew(): void
    {
        $browser = $this->browser();
        $first = (string) $this->begin($browser)->json('id');

        $again = (string) $this->begin($browser)->json('id');
        $other = (string) $this->begin($browser, 'changeClient', ['clientId' => 'aClientIdThatIsLong000'])->json('id');
        $this->dialog($browser, "/frontendReauthentications/{$first}/answers", ['way' => 'password', 'answer' => self::PASSWORD])->assertStatus(204);
        $afterGiven = (string) $this->begin($browser)->json('id');

        $this->assertSame($first, $again);
        $this->assertNotSame($first, $other, 'Another action is another reauthentication.');
        $this->assertNotSame($first, $afterGiven, 'A reauthentication given is never begun again.');
        $this->assertSame(1, (new Reauthentication)->newQuery()->where('sign_in_session_id', $browser['session']->id)->where('operation', 'registerClient')->whereNull('given_at')->count());
    }

    public function test_a_reauthentication_is_refused_for_an_operation_that_asks_none_and_for_path_parameters_not_its_own(): void
    {
        $browser = $this->browser();

        $this->dialog($browser, '/frontendReauthentications', ['operationId' => 'listClients', 'pathParameters' => (object) []])->assertStatus(422)->assertJsonPath('error.code', 'noReauthenticationAsked');
        $this->dialog($browser, '/frontendReauthentications', ['operationId' => 'changeClient', 'pathParameters' => (object) []])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pathParameters']]]);
        $this->assertSame(0, (new Reauthentication)->newQuery()->where('sign_in_session_id', $browser['session']->id)->count());
    }

    public function test_an_undeclared_field_is_refused_on_each_operation_that_takes_input(): void
    {
        // The test makes more refusals from one caller than the failure limit allows.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 1000);
        $browser = $this->browser();
        $reauthenticationId = (string) $this->begin($browser)->json('id');

        $this->dialog($browser, '/frontendReauthentications', ['operationId' => 'registerClient', 'pathParameters' => (object) [], 'returnAddress' => 'https://elsewhere.example.org/'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['returnAddress']]]);
        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => self::PASSWORD, 'remember' => true])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['remember']]]);
        $this->dialog($browser, '/frontendReauthentications/openedLinks', ['secret' => 'x', 'reauthenticationId' => $reauthenticationId])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reauthenticationId']]]);
        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'emailedLink', 'answer' => 'x'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['way']]]);
        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links", ['to' => 'someone@example.org'])->assertStatus(400);
        $this->dialog($browser, '/frontendReauthentications/linkPresses', ['reauthenticationId' => $reauthenticationId])->assertStatus(400);
        $this->assertSame([], $this->notifier->sent);
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
    }

    public function test_a_reauthentication_given_by_password_stands_for_the_next_such_action_and_keeps_the_browser_handle(): void
    {
        $browser = $this->browser();
        $personId = $browser['person']->public_id;
        $reauthenticationId = (string) $this->begin($browser, 'makePersonalToken', ['personId' => $personId])->json('id');
        $before = $browser['handle'];

        $given = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => self::PASSWORD]);

        $given->assertStatus(204);
        $this->assertSame('no-store', $given->headers->get('Cache-Control'));
        $this->assertSame($before, $browser['handle'], 'A reauthentication given through a first-party frontend gives the browser no new handle.');
        $this->assertTrue($this->hasRow($before), 'The handle still names the browser\'s session.');
        $this->assertSame(SignInFactor::Password, $this->reauthentication($reauthenticationId)->given_with);
        $this->callOperation('POST', "/api/v1/people/{$personId}/personalTokens", ['name' => 'Proven script'], $browser['token'])->assertStatus(201);
        $this->callOperation('POST', "/api/v1/people/{$personId}/personalTokens", ['name' => 'Second script'], $browser['token'])->assertStatus(201);
    }

    public function test_a_recovery_code_gives_the_reauthentication_and_keeps_the_handle_and_a_password_is_refused_for_a_person_with_a_second_factor(): void
    {
        $browser = $this->browser(secondFactor: true);
        $codes = $this->recoveryCodes($browser['person']);
        $reauthenticationId = (string) $this->begin($browser)->json('id');
        $before = $browser['handle'];

        $byPassword = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => self::PASSWORD]);
        $wrong = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'authenticatorCode', 'answer' => '000000']);
        $given = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'recoveryCode', 'answer' => $codes[0]]);

        $byPassword->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $wrong->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['answer'], array_keys((array) $wrong->json('error.fields')), 'A wrong answer is named by the field it was sent in.');
        $given->assertStatus(204);
        $this->assertSame($before, $browser['handle'], 'A reauthentication given with a second factor keeps the handle.');
        $this->assertSame(SignInFactor::AuthenticatorCode, $this->reauthentication($reauthenticationId)->given_with, 'A recovery code stands in for the app it is the fallback of.');
    }

    public function test_a_wait_after_too_many_wrong_second_factor_answers_says_its_seconds_and_the_reauthentication_is_given_once_they_are_past(): void
    {
        $this->freezeTime();
        $browser = $this->browser(secondFactor: true);
        $codes = $this->recoveryCodes($browser['person']);
        $reauthenticationId = (string) $this->begin($browser)->json('id');
        $path = "/frontendReauthentications/{$reauthenticationId}/answers";

        $first = $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => 'aaaaa-aaaaa-aaaaa-aaaaa']);
        $held = $first;
        for ($guess = 1; $guess < 12 && $held->getStatusCode() !== 429; $guess++) {
            $held = $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => 'aaaaa-aaaaa-aaaaa-aaaaa']);
        }
        $this->travel(WrongAnswers::FIRST_WAIT_SECONDS + 1)->seconds();
        $given = $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => $codes[0]]);

        $first->assertStatus(400);
        $this->assertNull($first->headers->get('Retry-After'), 'A wrong answer that was checked carries no wait.');
        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame((string) WrongAnswers::FIRST_WAIT_SECONDS, $held->headers->get('Retry-After'));
        $given->assertStatus(204);
        $this->assertNotNull($this->reauthentication($reauthenticationId)->given_at);
    }

    public function test_another_persons_reauthentication_is_refused_and_an_unknown_one_alike_and_nothing_is_given(): void
    {
        $mine = $this->browser();
        $theirs = $this->browser();
        $theirReauthentication = (string) $this->begin($theirs)->json('id');

        $answers = $this->dialog($mine, "/frontendReauthentications/{$theirReauthentication}/answers", ['way' => 'password', 'answer' => self::PASSWORD]);
        $links = $this->dialog($mine, "/frontendReauthentications/{$theirReauthentication}/links");
        $unknown = $this->dialog($mine, '/frontendReauthentications/Nev3rAsked00000000000a/answers', ['way' => 'password', 'answer' => self::PASSWORD]);

        foreach ([$answers, $links, $unknown] as $refused) {
            $refused->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertSame((string) json_encode($unknown->json()), (string) json_encode($answers->json()), 'Another person\'s reauthentication is answered as one that does not exist.');
        $this->assertSame((string) json_encode($unknown->json()), (string) json_encode($links->json()), 'Another person\'s reauthentication is answered as one that does not exist.');
        $this->assertNull($this->reauthentication($theirReauthentication)->given_at);
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_a_reauthentication_of_the_same_person_asked_in_another_browser_is_given_only_there(): void
    {
        $person = $this->people->withSignIn();
        $here = $this->browser(person: $person);
        $there = $this->browser(person: $person);
        $reauthenticationId = (string) $this->begin($there)->json('id');

        $this->dialog($here, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => self::PASSWORD])
            ->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
    }

    public function test_without_the_token_or_without_the_marked_key_the_dialog_is_refused(): void
    {
        $browser = $this->browser();
        $body = ['operationId' => 'registerClient', 'pathParameters' => (object) []];

        $keyAlone = $this->callOperation('POST', '/api/v1/frontendReauthentications', $body, $this->frontend->headers($browser['handle']));
        $keyAlone->assertStatus(403)->assertJsonPath('error.permission', 'members.signIn.mine.create');
        $this->callOperation('POST', '/api/v1/frontendReauthentications', $body, $browser['token'])->assertStatus(403)->assertJsonPath('error.permission', 'system.signIn.pass');
        $this->assertSame(0, (new Reauthentication)->newQuery()->where('sign_in_session_id', $browser['session']->id)->count());
    }
}
