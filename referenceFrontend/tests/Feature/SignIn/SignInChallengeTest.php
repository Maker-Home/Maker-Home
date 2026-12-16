<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\ApiClient\ApiTransport;
use App\Http\Middleware\ContentSecurityHeaders;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The check on the frontend's sign-in pages (docs/design.md SEC-15, SEC-18): while the organization's
 * answer says a check is asked, the sign-in form, the page that asks for a link, the reset page and the
 * page that sets a new password read a challenge for the form `signIn` and draw it, with their button
 * switched off until it answers, and allow the check's host on their own answer alone; the press passes
 * the answer on. While none is asked, no challenge is read and nothing is drawn. Where the server gives
 * none, the form says it cannot be sent now and its button stays off.
 */
final class SignInChallengeTest extends TestCase
{
    private const string CHALLENGE = '/api/v1/frontendSignIns/challenge';

    private const string CHALLENGE_ID = 'aSignInChallengeId';

    private const string HOST = 'https://checks.example.net';

    private ScriptedApi $api;

    public function test_while_no_check_is_asked_no_challenge_is_read_and_nothing_is_drawn(): void
    {
        $this->script(false);

        foreach (['/sign-in', '/sign-in/link-request', '/sign-in/reset'] as $path) {
            $page = $this->get($path)->assertOk();

            $page->assertDontSee('data-testid="challenge"', false);
            $this->assertStringNotContainsString(self::HOST, (string) $page->headers->get(ContentSecurityHeaders::HEADER), $path);
        }
        $this->assertSame([], $this->api->callsTo('GET', self::CHALLENGE));
    }

    public function test_while_a_check_is_asked_each_sign_in_form_draws_it_with_its_button_off_and_allows_its_host(): void
    {
        $this->script(true);

        foreach (['/sign-in' => 'Sign in', '/sign-in/link-request' => 'Send me a sign-in link', '/sign-in/reset' => 'Send me a reset link'] as $path => $press) {
            $page = $this->get($path)->assertOk();

            $html = (string) $page->getContent();
            $page->assertSee('data-mh-challenge="'.self::CHALLENGE_ID.'"', false)->assertSee('data-mh-challenge-answer="'.self::CHALLENGE_ID.'"', false)
                ->assertSee('Complete the check above, and '.$press.' can then be pressed.');
            $this->assertMatchesRegularExpression('#disabled data-mh-challenge-send="'.self::CHALLENGE_ID.'"[^>]*>\s*'.preg_quote($press, '#').'\s*</button>#', $html, $path);
            $policy = (string) $page->headers->get(ContentSecurityHeaders::HEADER);
            $this->assertStringContainsString(self::HOST, $policy, $path);
        }
        $this->assertNotSame([], $this->api->callsTo('GET', self::CHALLENGE));
    }

    public function test_the_press_passes_the_answer_on(): void
    {
        $this->script(true);
        $this->api->respond('POST', '/api/v1/frontendSignIns/linkRequests', 202);

        $this->post('/sign-in/link-request', ['address' => 'someone@example.org', 'challengeAnswer' => self::CHALLENGE_ID.'.aToken'])->assertRedirect('/sign-in/link-request');

        $this->assertSame(self::CHALLENGE_ID.'.aToken', $this->api->callsTo('POST', '/api/v1/frontendSignIns/linkRequests')[0]['body']['challengeAnswer'] ?? null);
    }

    public function test_where_the_server_gives_no_challenge_the_form_says_it_cannot_be_sent_and_its_button_stays_off(): void
    {
        $this->api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, ['etag' => '"r80d704870e1a5ec6c6f99754d9d3474c"', ...A::organization(), 'challengeRequired' => true])
            ->always('POST', '/api/v1/frontendSignIns/passkeyChallenges', 200, A::passkeySignInChallenge())
            ->always('GET', self::CHALLENGE, 503, ['error' => ['code' => 'unavailable', 'message' => 'No check can be shown just now.', 'devMessage' => 'No challenge plugin.', 'fields' => new \stdClass]]);
        $this->app->instance(ApiTransport::class, $this->api);

        $page = $this->get('/sign-in/reset')->assertOk();

        $page->assertSee('data-testid="challengeUnavailable"', false)->assertDontSee('data-testid="challengeWidget"', false);
        $this->assertMatchesRegularExpression('#disabled[^>]*>\s*Send me a reset link\s*</button>#', (string) $page->getContent());
    }

    /**
     * Script the API: the organization, with a check asked or not, the passkey's challenge the sign-in
     * page asks for, and the sign-in's challenge.
     *
     * @param  bool  $asked  Whether a check is asked of the visitor.
     */
    private function script(bool $asked): void
    {
        $this->api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, ['etag' => '"r80d704870e1a5ec6c6f99754d9d3474c"', ...A::organization(), 'challengeRequired' => $asked])
            ->always('POST', '/api/v1/frontendSignIns/passkeyChallenges', 200, A::passkeySignInChallenge())
            ->always('GET', self::CHALLENGE, 200, ['etag' => '"r72156cdf11c63683be999092113dcffa"', 'challengeId' => self::CHALLENGE_ID, 'parameters' => [
                'scriptUrl' => self::HOST.'/widget/api.js',
                'widgetClass' => 'service-check',
                'renderFunction' => 'checks.render',
                'sitekey' => 'aSiteKey',
                'action' => 'signIn',
            ]]);
        $this->app->instance(ApiTransport::class, $this->api);
    }
}
