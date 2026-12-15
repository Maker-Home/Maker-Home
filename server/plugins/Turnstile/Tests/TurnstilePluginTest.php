<?php

declare(strict_types=1);

namespace Plugins\Turnstile\Tests;

use App\Contracts\Capabilities\Challenge;
use App\Contracts\Capabilities\ChallengeAnswer;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ChallengeRequest;
use App\Contracts\Capabilities\ChallengeVerdict;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ChallengeAbility;
use App\Enums\Integrations\ChallengeForm;
use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Plugins\Turnstile\TurnstileApi;
use Plugins\Turnstile\TurnstilePlugin;
use Plugins\Turnstile\TurnstileSettings;
use Tests\Support\Integrations\Conformance\ChallengeInterfaceConformance;

/**
 * The check in front of a public paying page by Cloudflare Turnstile (docs/design.md SEC-12, SEC-15)
 * passes the `challengeInterface` conformance suite, and checks an answer as Cloudflare's page on
 * server-side validation documents it: one form posted to the siteverify address with the secret key, the
 * token, the caller's address and a fresh idempotency key. An answer passes only where Cloudflare says it
 * succeeded for the check it answers and the action of the type of form it was sent from; anything else Cloudflare refuses is a
 * verdict that did not pass, and Cloudflare out of reach, failing or refusing the key is `unavailable`.
 * Neither the secret key nor a token reaches the log, a refusal or a verdict.
 */
final class TurnstilePluginTest extends ChallengeInterfaceConformance
{
    /** The caller's address. */
    private const string CALLER = '198.51.100.7';

    /** The plugin's world, fresh for each test. */
    private TurnstileHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new TurnstileHarness;
    }

    /**
     * The plugin, with both keys set.
     */
    #[\Override]
    protected function challenges(): ChallengeInterface
    {
        return $this->harness->plugin();
    }

    /**
     * The token the widget gives a person who solves it.
     *
     * @param  Challenge  $challenge  The challenge the widget was drawn for.
     */
    #[\Override]
    protected function passingResponse(Challenge $challenge): string
    {
        return $this->harness->cloudflare->solve($challenge);
    }

    /**
     * Its manifest fits the contracts and says it passes most people without asking.
     */
    public function test_its_manifest_fits_the_contracts_and_says_it_passes_most_people_without_asking(): void
    {
        $manifest = self::manifest();

        $this->assertNull(PluginFolders::unfit($manifest));
        $this->assertSame(Capability::ChallengeInterface, $manifest->capability);
        $this->assertSame([ChallengeAbility::PassesWithoutAsking], $manifest->abilities);
        $this->assertTrue(PluginFolders::hasExternalServices($manifest), 'It reaches Cloudflare.');
        $this->assertNotNull($manifest->devModeCredentials, 'A development site gives it Cloudflare\'s test keys.');
        foreach (['siteKey' => false, 'secretKey' => true] as $key => $secret) {
            $this->assertSame($secret, $manifest->setting($key)?->secret, $key);
            $this->assertNotSame('', $manifest->setting($key)->description, $key);
        }
        $this->assertStringContainsString('one widget', (string) $manifest->leastAuthority);
    }

    /**
     * A challenge is a fresh id and what the page draws the widget with and asks Cloudflare nothing.
     */
    public function test_a_challenge_is_a_fresh_id_and_what_the_page_draws_the_widget_with_and_asks_cloudflare_nothing(): void
    {
        $plugin = $this->harness->plugin();

        $first = $plugin->issue(new ChallengeRequest(ChallengeForm::Checkout, self::CALLER));
        $second = $plugin->issue(new ChallengeRequest(ChallengeForm::Checkout, self::CALLER));

        $this->assertInstanceOf(Challenge::class, $first);
        $this->assertInstanceOf(Challenge::class, $second);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{22}$/', $first->challengeId);
        $this->assertNotSame($first->challengeId, $second->challengeId);
        $this->assertSame([
            'scriptUrl' => 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
            'widgetClass' => 'turnstile-widget',
            'renderFunction' => 'turnstile.render',
            'removeFunction' => 'turnstile.remove',
            'sitekey' => RecordedTurnstile::SITE_KEY,
            'action' => 'checkout',
            'cData' => $first->challengeId,
        ], $first->parameters);
        $this->assertSame([], $this->harness->cloudflare->requests());
    }

    /**
     * No challenge is issued while a key is not set.
     */
    public function test_no_challenge_is_issued_while_a_key_is_not_set(): void
    {
        foreach (['siteKey' => null, 'secretKey' => null] as $key => $value) {
            $issued = $this->harness->plugin([$key => $value])->issue(new ChallengeRequest(ChallengeForm::Checkout, self::CALLER));

            $this->assertInstanceOf(Refusal::class, $issued, $key);
            $this->assertSame(RefusalCode::Unavailable, $issued->code);
            $this->assertArrayHasKey($key, $issued->fields);
        }
        $issued = $this->harness->plugin(['siteKey' => 'a key <with> markup'])->issue(new ChallengeRequest(ChallengeForm::Checkout, self::CALLER));
        $this->assertInstanceOf(Refusal::class, $issued, 'A site key not of its form is never written into a page.');
    }

    /**
     * An answer is checked with one form of exactly its fields and a fresh idempotency key each time.
     */
    public function test_an_answer_is_checked_with_one_form_of_exactly_its_fields_and_a_fresh_idempotency_key_each_time(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $this->issued($plugin);
        $token = $this->harness->cloudflare->solve($challenge);

        $verdict = $plugin->verify(new ChallengeAnswer($challenge->challengeId, $token, self::CALLER, ChallengeForm::Checkout));
        $plugin->verify(new ChallengeAnswer($challenge->challengeId, $token, self::CALLER, ChallengeForm::Checkout));

        $this->assertInstanceOf(ChallengeVerdict::class, $verdict);
        $this->assertTrue($verdict->passed);
        $requests = $this->harness->cloudflare->requests();
        $this->assertCount(2, $requests);
        $this->assertSame(['POST', TurnstileApi::VERIFY_URL], [$requests[0]->method(), $requests[0]->url()]);
        $this->assertTrue($requests[0]->isForm());
        $data = $requests[0]->data();
        $this->assertSame(['secret', 'response', 'idempotency_key', 'remoteip'], array_keys($data));
        $this->assertSame([RecordedTurnstile::SECRET_KEY, $token, self::CALLER], [$data['secret'], $data['response'], $data['remoteip']]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $data['idempotency_key']);
        $this->assertNotSame($data['idempotency_key'], $requests[1]->data()['idempotency_key']);
    }

    /**
     * An address that is not one is not sent.
     */
    public function test_an_address_that_is_not_one_is_not_sent(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $this->issued($plugin);

        $plugin->verify(new ChallengeAnswer($challenge->challengeId, $this->harness->cloudflare->solve($challenge), 'not an address', ChallengeForm::Checkout));

        $this->assertArrayNotHasKey('remoteip', $this->harness->cloudflare->requests()[0]->data());
    }

    /**
     * A token checked once already does not pass.
     */
    public function test_a_token_checked_once_already_does_not_pass(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $this->issued($plugin);
        $answer = new ChallengeAnswer($challenge->challengeId, $this->harness->cloudflare->solve($challenge), self::CALLER, ChallengeForm::Checkout);

        $this->assertTrue($this->verdict($plugin->verify($answer))->passed);
        $again = $this->verdict($plugin->verify($answer));

        $this->assertFalse($again->passed);
        $this->assertNotNull($again->reason);
    }

    /**
     * A token given for another check does not pass.
     */
    public function test_a_token_given_for_another_check_does_not_pass(): void
    {
        $plugin = $this->harness->plugin();
        $shown = $this->issued($plugin);
        $other = $this->issued($plugin);

        $forOther = $this->verdict($plugin->verify(new ChallengeAnswer($shown->challengeId, $this->harness->cloudflare->solve($other), self::CALLER, ChallengeForm::Checkout)));
        $drawnOtherwise = $this->verdict($plugin->verify(new ChallengeAnswer($shown->challengeId, $this->harness->cloudflare->solve($shown, cData: 'someoneElsesCheck'), self::CALLER, ChallengeForm::Checkout)));

        $this->assertFalse($forOther->passed, 'A token is bound to the check it was drawn for.');
        $this->assertFalse($drawnOtherwise->passed);
        $this->assertSame('The answer was given for another check.', $forOther->reason);
    }

    /**
     * A token given on another form does not pass.
     */
    public function test_a_token_given_on_another_form_does_not_pass(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $this->issued($plugin);

        $verdict = $this->verdict($plugin->verify(new ChallengeAnswer($challenge->challengeId, $this->harness->cloudflare->solve($challenge, action: 'login'), self::CALLER, ChallengeForm::Checkout)));

        $this->assertFalse($verdict->passed);
        $this->assertSame('The answer was given on another form.', $verdict->reason);
    }

    /**
     * The action is the type of form the check is drawn on, and a token passes only for that type: one
     * drawn on a sign-in form passes for a sign-in and not for a checkout.
     */
    public function test_a_token_passes_only_for_the_type_of_form_it_was_drawn_on(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $plugin->issue(new ChallengeRequest(ChallengeForm::SignIn, self::CALLER));
        $this->assertInstanceOf(Challenge::class, $challenge);
        $this->assertSame('signIn', $challenge->parameters['action']);

        $asCheckout = $this->verdict($plugin->verify(new ChallengeAnswer($challenge->challengeId, $this->harness->cloudflare->solve($challenge), self::CALLER, ChallengeForm::Checkout)));
        $asSignIn = $this->verdict($plugin->verify(new ChallengeAnswer($challenge->challengeId, $this->harness->cloudflare->solve($challenge), self::CALLER, ChallengeForm::SignIn)));

        $this->assertFalse($asCheckout->passed);
        $this->assertSame('The answer was given on another form.', $asCheckout->reason);
        $this->assertTrue($asSignIn->passed);
    }

    /**
     * A token Cloudflare never gave or that expired does not pass.
     */
    public function test_a_token_cloudflare_never_gave_or_that_expired_does_not_pass(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $this->issued($plugin);
        $late = $this->harness->cloudflare->solve($challenge);

        $never = $this->verdict($plugin->verify(new ChallengeAnswer($challenge->challengeId, '0.notATokenCloudflareGave', self::CALLER, ChallengeForm::Checkout)));
        $this->harness->cloudflare->now += 301;
        $expired = $this->verdict($plugin->verify(new ChallengeAnswer($challenge->challengeId, $late, self::CALLER, ChallengeForm::Checkout)));

        $this->assertFalse($never->passed);
        $this->assertFalse($expired->passed);
    }

    /**
     * A token solved longer ago than one lasts does not pass whatever Cloudflare says.
     */
    public function test_a_token_solved_longer_ago_than_one_lasts_does_not_pass_whatever_cloudflare_says(): void
    {
        $challenge = $this->issued($this->harness->plugin());
        $token = $this->harness->cloudflare->solve($challenge);

        $verdict = $this->verdict($this->harness->plugin([], $this->harness->cloudflare->now + TurnstilePlugin::TOKEN_SECONDS + 1)->verify(new ChallengeAnswer($challenge->challengeId, $token, self::CALLER, ChallengeForm::Checkout)));

        $this->assertFalse($verdict->passed);
    }

    /**
     * A token Cloudflare passes without saying when it was solved does not pass.
     */
    public function test_a_token_cloudflare_passes_without_saying_when_it_was_solved_does_not_pass(): void
    {
        $challenge = $this->issued($this->harness->plugin());
        $token = $this->harness->cloudflare->solve($challenge);
        $this->harness->cloudflare->withoutSolvedTime = true;

        $verdict = $this->verdict($this->harness->plugin()->verify(new ChallengeAnswer($challenge->challengeId, $token, self::CALLER, ChallengeForm::Checkout)));

        $this->assertFalse($verdict->passed);
    }

    /**
     * An answer not of its form does not pass and is not sent.
     */
    public function test_an_answer_not_of_its_form_does_not_pass_and_is_not_sent(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $this->issued($plugin);
        $token = $this->harness->cloudflare->solve($challenge);

        foreach ([
            new ChallengeAnswer('not-an-id-of-this-plugin', $token, self::CALLER, ChallengeForm::Checkout),
            new ChallengeAnswer($challenge->challengeId, '', self::CALLER, ChallengeForm::Checkout),
            new ChallengeAnswer($challenge->challengeId, str_repeat('a', TurnstilePlugin::TOKEN_MAX_LENGTH + 1), self::CALLER, ChallengeForm::Checkout),
            new ChallengeAnswer($challenge->challengeId, "a token\nwith a line", self::CALLER, ChallengeForm::Checkout),
        ] as $answer) {
            $this->assertFalse($this->verdict($plugin->verify($answer))->passed);
        }
        $this->assertSame([], $this->harness->cloudflare->requests());
    }

    /**
     * Cloudflare out of reach or failing is unavailable and logged once.
     */
    public function test_cloudflare_out_of_reach_or_failing_is_unavailable_and_logged_once(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $this->issued($plugin);
        $answer = new ChallengeAnswer($challenge->challengeId, $this->harness->cloudflare->solve($challenge), self::CALLER, ChallengeForm::Checkout);

        $this->harness->cloudflare->unreachable = true;
        $unreachable = $plugin->verify($answer);
        $plugin->verify($answer);
        $this->harness->cloudflare->unreachable = false;
        $this->harness->cloudflare->failing = 502;
        $failing = $plugin->verify($answer);
        $this->harness->cloudflare->failing = null;
        $this->harness->cloudflare->refusing = 'internal-error';
        $internal = $plugin->verify($answer);

        foreach ([$unreachable, $failing, $internal] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::Unavailable, $refused->code);
        }
        $this->assertCount(2, $this->harness->log->messages('error'), 'Out of reach is logged once in a while, and failing once.');
    }

    /**
     * A secret key Cloudflare refuses or none is unavailable and logged with Cloudflare's code.
     */
    public function test_a_secret_key_cloudflare_refuses_or_none_is_unavailable_and_logged_with_cloudflare_s_code(): void
    {
        $challenge = $this->issued($this->harness->plugin());
        $answer = new ChallengeAnswer($challenge->challengeId, $this->harness->cloudflare->solve($challenge), self::CALLER, ChallengeForm::Checkout);

        $refused = $this->harness->plugin(['secretKey' => 'anotherSecretCloudflareNeverIssued'])->verify($answer);
        $unset = $this->harness->plugin(['secretKey' => null])->verify($answer);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertInstanceOf(Refusal::class, $unset);
        $this->assertSame(RefusalCode::Unavailable, $unset->code);
        $this->assertCount(1, $this->harness->cloudflare->requests(), 'No call is made without a secret key.');
        $entries = $this->harness->log->entries();
        $this->assertSame('invalid-input-secret', $entries[0]['context']['errorCode']);
        $this->assertCount(2, $this->harness->log->messages('error'));
    }

    /**
     * Neither the secret key nor a token reaches the log, a refusal or a verdict.
     */
    public function test_neither_the_secret_key_nor_a_token_reaches_the_log_a_refusal_or_a_verdict(): void
    {
        $plugin = $this->harness->plugin();
        $challenge = $this->issued($plugin);
        $token = $this->harness->cloudflare->solve($challenge);
        $answer = new ChallengeAnswer($challenge->challengeId, $token, self::CALLER, ChallengeForm::Checkout);
        $wrongKey = 'anotherSecretCloudflareNeverIssued';

        $results = [$plugin->verify($answer), $plugin->verify($answer), $this->harness->plugin(['secretKey' => $wrongKey])->verify($answer)];
        $this->harness->cloudflare->unreachable = true;
        $results[] = $plugin->verify($answer);
        $this->harness->cloudflare->unreachable = false;
        $this->harness->cloudflare->failing = 500;
        $results[] = $plugin->verify($answer);
        $results[] = $plugin->selfTest();

        $this->assertSame([RecordedTurnstile::SECRET_KEY, $token], [$this->harness->cloudflare->requests()[0]->data()['secret'], $this->harness->cloudflare->requests()[0]->data()['response']], 'Both went to Cloudflare, where they belong.');
        $this->assertNotSame([], $this->harness->log->entries());
        $written = json_encode($this->harness->log->entries()).print_r($results, true);
        foreach ([RecordedTurnstile::SECRET_KEY, $token, $wrongKey] as $secret) {
            $this->assertStringNotContainsString($secret, $written);
        }
    }

    /**
     * A dump of the settings shows no secret.
     */
    public function test_a_dump_of_the_settings_shows_no_secret(): void
    {
        $dump = print_r(TurnstileSettings::read(new PluginSettings(TurnstileHarness::settings())), true);

        $this->assertStringContainsString(RecordedTurnstile::SITE_KEY, $dump);
        $this->assertStringNotContainsString(RecordedTurnstile::SECRET_KEY, $dump);
    }

    /**
     * Its own test says whether Cloudflare took the secret key.
     */
    public function test_its_own_test_says_whether_cloudflare_took_the_secret_key(): void
    {
        $taken = $this->harness->plugin()->selfTest();
        $refused = $this->harness->plugin(['secretKey' => 'anotherSecretCloudflareNeverIssued'])->selfTest();
        $unset = $this->harness->plugin(['siteKey' => null])->selfTest();

        $this->assertTrue($taken->passed, $taken->detail);
        $this->assertFalse($refused->passed);
        $this->assertFalse($unset->passed);
        $this->assertSame(TurnstilePlugin::SELF_TEST_TOKEN, $this->harness->cloudflare->requests()[0]->data()['response']);
        $this->assertCount(2, $this->harness->cloudflare->requests(), 'Without a key nothing is asked.');
    }

    /**
     * A challenge the plugin issued for a checkout.
     *
     * @param  ChallengeInterface  $plugin  The plugin.
     */
    private function issued(ChallengeInterface $plugin): Challenge
    {
        $challenge = $plugin->issue(new ChallengeRequest(ChallengeForm::Checkout, self::CALLER));
        $this->assertInstanceOf(Challenge::class, $challenge);

        return $challenge;
    }

    /**
     * A verdict, where it is one.
     *
     * @param  ChallengeVerdict|Refusal  $verdict  What the plugin answered.
     */
    private function verdict(ChallengeVerdict|Refusal $verdict): ChallengeVerdict
    {
        $this->assertInstanceOf(ChallengeVerdict::class, $verdict);

        return $verdict;
    }

    /**
     * The plugin's manifest, as the registry reads it.
     */
    private static function manifest(): PluginManifest
    {
        return PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Turnstile');
    }
}
