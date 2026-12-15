<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\ApiTransport;
use App\Services\Admin\AdminFeedback;
use Illuminate\Contracts\Session\Session;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * The presses on a person's own passkeys and security keys (App\Http\Controllers\Portal\Passkeys), each
 * made from How you sign in and coming back there (its list is SignInSecurityTest's): a set-up begun
 * through a reauthentication, answered by the one step with its name filled in from the browser, and the
 * server's options handed to passkey.js untouched; what the browser made registered and the new recovery
 * codes shown once, with one Done; a refused registration, whose name the next press carries; and a
 * passkey removed through a reauthentication (docs/design.md POR-16, SEC-2, D199). The browser's answer is a
 * secret: no test finds it in the session, the log or a page, and none finds the codes after their page.
 */
final class PasskeysTest extends PortalTestCase
{
    /** The browser's answer to the set-up's options, as passkey.js writes it. */
    private const string ANSWER = '{"id":"credentialSentOnce","rawId":"credentialSentOnce","type":"public-key","response":{"clientDataJSON":"clientDataSentOnce","attestationObject":"attestationSentOnce"}}';

    /** A recovery code the registration answers. */
    private const string CODE = 'recoveryCodeShownOnce1';

    public function test_a_set_up_is_begun_through_a_reauthentication_and_hands_the_servers_options_to_the_script(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);
        $options = '{"challenge":"aChallenge","rp":{"id":"localhost","name":"Members"},"user":{"id":"dXNlcg","name":"member@example.org","displayName":"Sample Member"}}';

        $page = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps', 201, ['setUpId' => 'aSetUpOfThisBrowser0001', 'options' => $options], '/portal/security/signIn', 'POST', '/portal/security/passkeySetUps', [], 'beginPasskeySetUp', ['personId' => $this->personId]);

        self::assertPortalPage($page);
        $page->assertSee('<h1 class="page-title">Add a passkey or security key</h1>', false)->assertSee('data-testid="makePasskey"', false);
        $page->assertSee('<form method="post" action="http://localhost/portal/security/passkeys" data-mh-passkey="create" data-mh-passkey-options="'.e($options).'">', false);
        $page->assertSee('<input type="hidden" name="setUpId" value="aSetUpOfThisBrowser0001">', false)->assertSee('<input type="hidden" name="answer" value="">', false);
        $page->assertSee('<label class="form-label" for="passkeyName">Name</label>', false)->assertSee('What you will call it, such as the phone or the key it is on.');
        $page->assertSee('Press Create passkey, then follow what your browser asks')->assertSee('It works on this site only. You also get new recovery codes, and your old ones stop working.');
        $page->assertSee('>Create passkey</button>', false)->assertSee('<a class="btn btn-link" href="http://localhost/portal/security/signIn">Cancel</a>', false);
        $page->assertSee('data-mh-passkey-problem', false)->assertSee('<noscript>', false)->assertDontSee('<input type="hidden" name="name"', false);
        $page->assertSee('<script src="/assets/passkey.js?v=', false);
        $this->assertNull($this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps')[1]['body'], 'Beginning sends nothing.');
    }

    public function test_the_step_names_the_passkey_after_the_browser_that_asked(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps', 201, ['setUpId' => 'aSetUpOfThisBrowser0001', 'options' => '{"challenge":"aChallenge"}']);

        $page = $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1')
            ->from('/portal/security/signIn')->post('/portal/security/passkeySetUps');

        $page->assertOk();
        $this->assertMatchesRegularExpression('#<input type="text" class="form-control" id="passkeyName" name="name" value="Safari on iPhone"#', (string) $page->getContent());
    }

    public function test_the_step_drawn_again_after_a_refused_registration_holds_the_name_typed(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/passkeys', 400, A::refusal('invalidArgument', 'That did not work. Begin again.'));
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps', 201, ['setUpId' => 'aSetUpOfThisBrowser0002', 'options' => '{"challenge":"aChallenge"}']);

        $this->post('/portal/security/passkeys', ['setUpId' => 'aSetUpOfThisBrowser0001', 'name' => 'Work key', 'answer' => self::ANSWER]);
        $html = (string) $this->get('/portal/security/signIn')->getContent();
        $this->assertMatchesRegularExpression('#data-testid="addPasskeyForm">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="name" value="Work key">#', $html, 'The button that adds one carries the name kept.');
        $page = $this->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0')
            ->post('/portal/security/passkeySetUps', ['name' => 'Work key']);

        $this->assertMatchesRegularExpression('#id="passkeyName" name="name" value="Work key"#', (string) $page->getContent());
        $page->assertDontSee('Firefox on Linux');
    }

    public function test_a_set_up_the_api_refuses_comes_back_to_the_form_in_its_words(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps', 429, A::refusal('overLimit', 'Too many requests just now.'));

        $response = $this->from('/portal/security/signIn')->post('/portal/security/passkeySetUps');

        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/signIn', 'Too many requests just now.');
    }

    public function test_the_passkey_the_browser_made_is_registered_and_the_new_codes_are_shown_once_and_kept_nowhere(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInAsMember();
        $this->scriptFactors([self::passkey('workKey', 'Work key', 'http://localhost', true)]);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/passkeys', 201, [
            'passkey' => self::passkey('workKey', 'Work key', 'http://localhost', true), 'recoveryCodes' => [self::CODE, 'recoveryCodeShownOnce2'],
        ]);

        $made = $this->from('/portal/security/passkeySetUps')->post('/portal/security/passkeys', ['setUpId' => 'aSetUpOfThisBrowser0001', 'name' => 'Work key', 'answer' => self::ANSWER]);

        self::assertPortalPage($made, 201);
        $made->assertSee('data-testid="recoveryCodes"', false)->assertSee(self::CODE)->assertSee('recoveryCodeShownOnce2');
        $made->assertSee('It works on this site, http://localhost, and nowhere else.')->assertSee('shown this once');
        $made->assertSee('<a class="btn btn-primary" href="'.route('portal.secondFactors.done').'" data-testid="secondFactorsDone">Done</a>', false)->assertDontSee(self::ANSWER, false);
        $made->assertDontSee('Back to your passkeys');
        $call = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/passkeys')[0];
        $this->assertSame(['setUpId' => 'aSetUpOfThisBrowser0001', 'name' => 'Work key', 'answer' => self::ANSWER], $call['body']);
        $this->assertArrayHasKey(ApiTransport::FIRST_PARTY, $call['headers']);
        $later = (string) $this->get('/portal/security/signIn')->getContent();
        foreach ([self::ANSWER, self::CODE] as $secret) {
            $this->assertStringNotContainsString($secret, $later);
            $this->assertStringNotContainsString($secret, serialize($this->app->make(Session::class)->all()));
            $this->assertStringNotContainsString($secret, self::logText($log));
        }
    }

    public function test_a_registration_the_api_refuses_comes_back_with_the_name_alone_and_is_never_kept_for_a_reauthentication(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInAsMember();
        $this->scriptFactors([]);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/passkeys', 400, A::refusal('invalidArgument', 'That did not work. Begin again.', ['name' => 'Give it a shorter name.']));

        $response = $this->from('/portal/security/passkeySetUps')->post('/portal/security/passkeys', ['setUpId' => 'aSetUpOfThisBrowser0001', 'name' => 'Work key', 'answer' => self::ANSWER]);

        $response->assertSessionHas(AdminFeedback::REFUSAL.'.form', 'addPasskey');
        $this->assertStringNotContainsString(self::ANSWER, serialize($this->app->make(Session::class)->all()));
        $response->assertRedirect('http://localhost/portal/security/signIn');
        $page = $this->get('/portal/security/signIn');
        $page->assertSee('data-testid="refusal"', false)->assertSee('That did not work. Begin again.')->assertSee('Give it a shorter name.');
        $this->assertMatchesRegularExpression('#data-testid="secondFactors".*That did not work\. Begin again\..*data-testid="recoveryCodeCount"#s', (string) $page->getContent(), 'The refusal is in the card of second factors.');
        $page->assertSee('<input type="hidden" name="name" value="Work key">', false);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/tokens/current/requestReauthentication'));
        $this->assertStringNotContainsString(self::ANSWER, self::logText($log));
    }

    public function test_a_registration_whose_call_fails_is_the_plain_error_page_without_the_answer_even_with_debug_on(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        config(['app.debug' => true]);
        $this->signInAsMember();

        $failed = $this->post('/portal/security/passkeys', ['setUpId' => 'aSetUpOfThisBrowser0001', 'name' => 'Work key', 'answer' => self::ANSWER]);

        $failed->assertStatus(500);
        $this->assertStringNotContainsString(self::ANSWER, (string) $failed->getContent());
        $this->assertStringNotContainsString('credentialSentOnce', self::logText($log));
        $this->assertStringNotContainsString(self::ANSWER, serialize($this->app->make(Session::class)->all()));
    }

    public function test_a_passkey_is_removed_through_a_reauthentication(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);
        $passkey = A::id('serverPasskey');

        $again = $this->sendThroughReauthentication('DELETE', '/api/v1/people/'.$this->personId.'/passkeys/'.$passkey, 204, null, '/portal/security/signIn', 'DELETE', '/portal/security/passkeys/'.$passkey, [], 'removePasskey', ['personId' => $this->personId, 'passkeyId' => $passkey]);

        $again->assertRedirect('http://localhost/portal/security/signIn');
        $this->get('/portal/security/signIn')->assertSee('Passkey removed');
    }

    public function test_a_passkey_the_api_does_not_find_comes_back_in_its_words(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);
        $passkey = A::id('someoneElsesPasskey');
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/passkeys/'.$passkey, 404, A::refusal('notFound', 'There is no such passkey.'));

        $response = $this->from('/portal/security/signIn')->delete('/portal/security/passkeys/'.$passkey);

        $response->assertSessionHas(AdminFeedback::REFUSAL.'.form', 'removePasskey');
        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/signIn', 'There is no such passkey.');
    }

    /**
     * Answer the person's second factors with these passkeys and no app, and how they sign in, whenever
     * How you sign in reads them.
     *
     * @param  list<array<string, mixed>>  $passkeys  The passkeys, as the API lists them.
     */
    private function scriptFactors(array $passkeys): void
    {
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 200, ['etag' => '"rdcb09780d1ed90449836c53313315430"', 'signInAddress' => 'member@example.org', 'hasPassword' => true, 'minPasswordLength' => 12, 'suggestedPasswordLength' => 16, 'signInAddressChangeWaitsUntil' => null]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/secondFactors', 200, [
            'etag' => '"r78a795859c6e7d5e77c370c8b73f6553"',
            'authenticators' => [],
            'passkeys' => $passkeys,
            'unusedRecoveryCodes' => $passkeys === [] ? 0 : 10,
            'setUpDue' => false,
        ]);
    }

    /**
     * A passkey as the API lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  What the person calls it.
     * @param  string  $origin  The address it belongs to.
     * @param  bool  $worksHere  Whether it works at the frontend's address.
     * @return array<string, mixed>
     */
    private static function passkey(string $word, string $name, string $origin, bool $worksHere): array
    {
        return ['id' => A::id($word), 'etag' => '"r985048d42afe19020b15682a3f8448e6"', 'name' => $name, 'origin' => $origin, 'worksHere' => $worksHere, 'signsIn' => true, 'createdAt' => A::MOMENT, 'lastUsedAt' => null];
    }

    /**
     * Everything the log holds as text: each message, its context, and any failure in it with its trace.
     *
     * @param  MemoryLogger  $log  The log.
     */
    private static function logText(MemoryLogger $log): string
    {
        $text = '';
        foreach ($log->entries() as $entry) {
            $text .= $entry['message']."\n";
            foreach ($entry['context'] as $value) {
                $text .= $value instanceof \Throwable ? $value->getMessage()."\n".$value->getTraceAsString()."\n" : var_export($value, true)."\n";
            }
        }

        return $text;
    }
}
