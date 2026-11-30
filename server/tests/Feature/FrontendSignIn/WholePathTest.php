<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Enums\EnvironmentName;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\SampleAdminFixture;

/**
 * The whole way a first-party frontend signs a person in, with no screen (docs/design.md API-13, SEC-2):
 * a marked key opens a browser's session, the browser is signed in with a password through
 * signInWithPassword, given a one-time code through issueSignInCode, and the code is exchanged at the token
 * address, and the token names the sign-in session the browser was signed in to. Once for the sample admin
 * of a developer's machine, and once for a person whose second factor is due, given through the second
 * factor step's two operations.
 */
final class WholePathTest extends FrontendSignInTestCase
{
    private const string BEGIN_STEP = '/api/v1/frontendSignIns/secondFactorSteps';

    private const string ANSWER_STEP = '/api/v1/frontendSignIns/secondFactorAnswers';

    public function test_the_sample_admin_is_signed_in_by_password_given_a_code_and_the_token_names_the_sign_in_session(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);
        $handle = $this->newHandle();

        $signedIn = $this->signIn(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD, $handle);

        $signedIn->assertStatus(200)->assertExactJson(['state' => 'signedIn']);
        $this->assertTokenNamesTheSession($admin, $this->handleOf($signedIn));
    }

    public function test_a_person_whose_second_factor_is_due_gives_it_through_the_step_and_the_token_names_the_sign_in_session(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->newHandle();

        $first = $this->signIn($this->addressOf($made['person']), self::PASSWORD, $handle);
        $first->assertStatus(200)->assertExactJson(['state' => 'secondFactorNeeded']);
        $this->assertSame([], $this->openSessionsOf($made['person']), 'Nothing is signed in before the second factor.');
        $waiting = $this->handleOf($first);
        $begun = $this->callOperation('POST', self::BEGIN_STEP, ['step' => 'signIn'], $this->through($waiting));
        $begun->assertStatus(200)->assertJsonPath('state', 'secondFactorNeeded');
        $answered = $this->callOperation('POST', self::ANSWER_STEP, [
            'step' => 'signIn',
            'way' => 'authenticatorCode',
            'answer' => $this->nextCode($made['secret']),
        ], $this->through($this->handleOf($begun)));

        $answered->assertStatus(200)->assertExactJson(['state' => 'signedIn']);
        $this->assertTokenNamesTheSession($made['person'], $this->handleOf($answered));
    }

    /**
     * Ask the signed-in browser's code, exchange it, and read the token back: it names the person, the
     * sign-in session the browser holds and the frontend's client.
     *
     * @param  Person  $person  Who was signed in.
     * @param  string  $handle  The signed-in browser's handle.
     */
    private function assertTokenNamesTheSession(Person $person, string $handle): void
    {
        $sessions = $this->openSessionsOf($person);
        $this->assertNotSame([], $sessions, 'The browser holds a sign-in session.');
        $session = $sessions[count($sessions) - 1];
        $this->assertInstanceOf(SignInSession::class, $session);

        $token = $this->tokenFor($handle);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $token)
            ->assertStatus(200)
            ->assertJsonPath('person.id', $person->public_id)
            ->assertJsonPath('signInSessionId', $session->public_id)
            ->assertJsonPath('clientId', $this->frontend->client->public_id);
    }
}
