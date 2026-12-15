<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Services\SignInPages\Passwords;
use App\Support\SignInPages\SignInPagesNotices;
use Tests\ApiTestCase;
use Tests\Support\Challenges\ChallengeOn;

/**
 * The challenge on a first-party frontend's emailed links (docs/design.md SEC-15, API-13): while a
 * challenge plugin is on, a request for a link and a new password from a link are refused
 * `challengeNeeded` without a passing answer, with nothing asked or changed, and go on with one.
 */
final class ChallengeTest extends FrontendSignInLinksTestCase
{
    use ChallengeOn;

    public function test_a_link_is_asked_only_with_a_passing_answer(): void
    {
        $address = $this->addressOf($this->people->withSignIn());
        $this->turnChallengeOn();

        $refused = $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn']);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'challengeNeeded');
        $this->assertSame(0, $this->waitingJobs(), 'Nothing is asked.');
        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn', 'challengeAnswer' => $this->passingChallengeAnswer()])->assertStatus(202);
        $this->assertSame(1, $this->waitingJobs());
    }

    public function test_a_new_password_is_set_only_with_a_passing_answer(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $handle = $this->opened($this->linkFor($this->addressOf($person), 'passwordReset', SignInPagesNotices::RESET_LINK));
        $this->turnChallengeOn();

        $refused = $this->pass('newPasswords', ['password' => 'a long enough new password'], $handle);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'challengeNeeded');
        $passwords = $this->app->make(Passwords::class);
        $this->assertFalse($passwords->matches($person, 'a long enough new password'), 'Nothing is changed.');
        $set = $this->pass('newPasswords', ['password' => 'a long enough new password', 'challengeAnswer' => $this->passingChallengeAnswer()], $handle);
        $set->assertStatus(200);
        $this->assertSame(['state' => 'signedIn'], ApiTestCase::withoutTags($set->json()));
        $this->assertTrue($passwords->matches($person, 'a long enough new password'));
    }
}
