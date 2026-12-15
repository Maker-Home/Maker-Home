<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\Integrations\ChallengeForm;
use App\Http\Middleware\SignInPages\PageHeaders;
use Tests\Support\Challenges\ChallengeOn;

/**
 * The challenge on the server's own sign-in pages (docs/design.md SEC-15, SEC-18): with no challenge plugin
 * on, no page draws a check and the policy stays strict; while one is on, the sign-in page's password
 * form, the page that asks for a link and the reset page draw it, with their button switched off, and
 * allow the check's host for scripts and frames on their own answer alone; a password or a request for a
 * link sent without a passing answer for the form `signIn` is sent back with what to do, and nothing is
 * checked, asked or signed in; with one, it goes on.
 */
final class ChallengeTest extends SignInPagesTestCase
{
    use ChallengeOn;

    private const string HOST = 'https://challenge.example.org';

    public function test_with_no_challenge_plugin_on_no_page_draws_a_check_and_the_policy_stays_strict(): void
    {
        foreach (['/signIn', '/signIn/link', '/signIn/reset'] as $path) {
            $page = $this->browse('GET', $path)->assertStatus(200);

            $page->assertDontSee('data-mh-challenge', false);
            $this->assertStringNotContainsString(self::HOST, (string) $page->headers->get(PageHeaders::POLICY_HEADER), $path);
        }
    }

    public function test_while_a_challenge_plugin_is_on_each_public_step_draws_the_check_and_allows_its_host_on_its_own_answer(): void
    {
        $this->turnChallengeOn();

        foreach (['/signIn', '/signIn/link', '/signIn/reset'] as $path) {
            $page = $this->browse('GET', $path)->assertStatus(200);

            $page->assertSee('data-testid="challengeWidget"', false)->assertSee('data-mh-widget-script="'.self::HOST.'/api.js"', false)
                ->assertSee('name="challengeAnswer"', false)->assertSee('disabled data-mh-challenge-send', false)
                ->assertSee('&quot;form&quot;:&quot;signIn&quot;', false);
            $policy = (string) $page->headers->get(PageHeaders::POLICY_HEADER);
            $this->assertStringContainsString("script-src 'self' ".self::HOST, $policy, $path);
            $this->assertStringContainsString('frame-src '.self::HOST, $policy, $path);
        }
        $this->assertStringNotContainsString(self::HOST, (string) $this->browse('GET', '/signIn/linkSent')->headers->get(PageHeaders::POLICY_HEADER), 'A page that draws no check keeps the strict policy.');
    }

    public function test_a_password_is_sent_back_unchecked_without_a_passing_answer_and_signs_in_with_one(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->turnChallengeOn();
        $this->browse('GET', '/signIn')->assertStatus(200);
        $this->hasher->checks = 0;

        $refused = $this->signInWithPassword($this->addressOf($person));
        $wrongForm = $this->browse('POST', '/signIn/password', ['address' => $this->addressOf($person), 'password' => self::PASSWORD, 'challengeAnswer' => $this->passingChallengeAnswer(ChallengeForm::Checkout)]);

        foreach ([$refused, $wrongForm] as $sentBack) {
            $this->assertSame('/signIn', $this->pathOf($sentBack));
        }
        $this->follow($wrongForm)->assertSee('Please complete the check that you are a person, then try again.');
        $this->assertSame(0, $this->hasher->checks, 'No password is checked without a passing answer.');
        $this->assertSame([], $this->openSessionsOf($person));

        $signedIn = $this->browse('POST', '/signIn/password', ['address' => $this->addressOf($person), 'password' => self::PASSWORD, 'challengeAnswer' => $this->passingChallengeAnswer()]);

        $this->assertSame('/signIn/security', $this->pathOf($signedIn));
        $this->assertCount(1, $this->openSessionsOf($person));
    }

    public function test_a_link_is_asked_only_with_a_passing_answer(): void
    {
        $address = $this->addressOf($this->people->withSignIn());
        $this->turnChallengeOn();
        $this->browse('GET', '/signIn/link')->assertStatus(200);

        $refused = $this->browse('POST', '/signIn/link', ['address' => $address]);

        $this->assertSame('/signIn/link', $this->pathOf($refused));
        $this->follow($refused)->assertSee('Please complete the check that you are a person, then try again.')->assertSee('value="'.e($address).'"', false);
        $this->assertSame(0, $this->waitingJobs(), 'Nothing is asked.');
        $asked = $this->browse('POST', '/signIn/link', ['address' => $address, 'challengeAnswer' => $this->passingChallengeAnswer()]);
        $this->assertSame('/signIn/linkSent', $this->pathOf($asked));
        $this->assertSame(1, $this->waitingJobs());
    }
}
