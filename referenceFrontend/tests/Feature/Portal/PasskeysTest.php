<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\ApiTransport;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\BrowserHandle;
use Illuminate\Contracts\Session\Session;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * The portal's passkeys page (App\Http\Controllers\Portal\Passkeys): the list, with a passkey of another
 * address said to work only there; a set-up begun through a reauthentication, with the server's options handed
 * to passkey.js untouched; what the browser made registered and the new recovery codes shown once; and a
 * passkey removed through a reauthentication (docs/design.md POR-16, SEC-2, D199). The browser's answer is a
 * secret: no test finds it in the session, the log or a page, and none finds the codes after their page.
 */
final class PasskeysTest extends PortalTestCase
{
    /** The browser's answer to the set-up's options, as passkey.js writes it. */
    private const string ANSWER = '{"id":"credentialSentOnce","rawId":"credentialSentOnce","type":"public-key","response":{"clientDataJSON":"clientDataSentOnce","attestationObject":"attestationSentOnce"}}';

    /** A recovery code the registration answers. */
    private const string CODE = 'recoveryCodeShownOnce1';

    /** The handle the browser's cookie holds. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    public function test_the_page_lists_each_passkey_and_says_one_of_another_address_works_only_there(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([
            self::passkey('phonePasskey', 'Phone', 'http://localhost', true),
            self::passkey('serverPasskey', 'Old laptop', 'https://server.mh.test', false),
        ]);

        $page = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/portal/security/passkeys');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="passkeys"', false)->assertSee('Phone')->assertSee('Old laptop');
        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="passkeysNotHere"'), 'Only the passkey of another address is said not to work here.');
        $page->assertSee('This one only works at https://server.mh.test, where you created it. It does not work on this site.');
        $page->assertSee('action="http://localhost/portal/security/passkeys/'.A::id('phonePasskey').'"', false);
        $page->assertSee('action="http://localhost/portal/security/passkeys/'.A::id('serverPasskey').'"', false);
        $page->assertSee('<label class="form-label" for="passkeyName">Name</label>', false)->assertSee('Add a passkey or security key');
        $page->assertSee('href="http://localhost/portal/security/secondFactors"', false);
        $page->assertDontSee('data-testid="passkeysNumberAddress"', false);
        $call = $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/secondFactors')[0];
        $this->assertArrayHasKey(ApiTransport::FIRST_PARTY, $call['headers']);
        $this->assertSame(self::HANDLE, $call['headers']['MH-Browser-Session'] ?? null, 'The call states the browser the cookie names.');
    }

    public function test_a_person_with_none_is_told_so(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);

        self::assertPortalPage($this->get('/portal/security/passkeys')->assertSee('You have no passkeys or security keys yet.'));
    }

    public function test_at_a_number_address_the_page_says_a_browser_refuses_passkeys_there(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);

        $this->get('http://127.0.0.1/portal/security/passkeys')->assertOk()->assertSee('data-testid="passkeysNumberAddress"', false);
    }

    public function test_a_list_the_api_refuses_is_the_refusal_page_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/secondFactors', 429, A::refusal('overLimit', 'Too many requests just now.'));

        self::assertPortalPage($this->get('/portal/security/passkeys')->assertSee('Too many requests just now.'), 429);
    }

    public function test_a_set_up_is_begun_through_a_reauthentication_and_hands_the_servers_options_to_the_script(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);
        $options = '{"challenge":"aChallenge","rp":{"id":"localhost","name":"Members"},"user":{"id":"dXNlcg","name":"member@example.org","displayName":"Sample Member"}}';

        $page = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps', 201, ['setUpId' => 'aSetUpOfThisBrowser0001', 'options' => $options], '/portal/security/passkeys', 'POST', '/portal/security/passkeySetUps', ['name' => 'Work key'], 'beginPasskeySetUp', ['personId' => $this->personId]);

        self::assertPortalPage($page);
        $page->assertSee('data-testid="makePasskey"', false)->assertSee('Work key');
        $page->assertSee('<form method="post" action="http://localhost/portal/security/passkeys" data-mh-passkey="create" data-mh-passkey-options="'.e($options).'">', false);
        $page->assertSee('<input type="hidden" name="setUpId" value="aSetUpOfThisBrowser0001">', false)->assertSee('<input type="hidden" name="name" value="Work key">', false)->assertSee('<input type="hidden" name="answer" value="">', false);
        $page->assertSee('data-mh-passkey-problem', false)->assertSee('<noscript>', false);
        $page->assertSee('<script src="/assets/passkey.js?v=', false);
        $this->assertNull($this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps')[1]['body'], 'Beginning sends nothing.');
    }

    public function test_a_set_up_the_api_refuses_comes_back_to_the_form_in_its_words(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/passkeySetUps', 429, A::refusal('overLimit', 'Too many requests just now.'));

        $answer = $this->from('/portal/security/passkeys')->post('/portal/security/passkeySetUps', ['name' => 'Work key']);

        $this->assertBackWithRefusal($answer, 'http://localhost/portal/security/passkeys', 'Too many requests just now.');
    }

    public function test_the_passkey_the_browser_made_is_registered_and_the_new_codes_are_shown_once_and_kept_nowhere(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInAsMember();
        $this->scriptFactors([self::passkey('workKey', 'Work key', 'http://localhost', true)]);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/passkeys', 201, [
            'passkey' => self::passkey('workKey', 'Work key', 'http://localhost', true), 'recoveryCodes' => [self::CODE, 'recoveryCodeShownOnce2'],
        ]);

        $made = $this->from('/portal/security/passkeySetUps')->post('/portal/security/passkeys', ['setUpId' => 'aSetUpOfThisBrowser0001', 'name' => 'Work key', 'answer' => self::ANSWER]);

        self::assertPortalPage($made, 201);
        $made->assertSee('data-testid="recoveryCodes"', false)->assertSee(self::CODE)->assertSee('recoveryCodeShownOnce2');
        $made->assertSee('It works on this site, http://localhost, and nowhere else.')->assertSee('shown this once');
        $made->assertSee('href="http://localhost/portal/security/secondFactors"', false)->assertDontSee(self::ANSWER, false);
        $call = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/passkeys')[0];
        $this->assertSame(['setUpId' => 'aSetUpOfThisBrowser0001', 'name' => 'Work key', 'answer' => self::ANSWER], $call['body']);
        $this->assertArrayHasKey(ApiTransport::FIRST_PARTY, $call['headers']);
        $later = (string) $this->get('/portal/security/passkeys')->getContent();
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
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/passkeys', 400, A::refusal('malformed', 'That did not work. Begin again.', ['name' => 'Give it a shorter name.']));

        $answer = $this->from('/portal/security/passkeySetUps')->post('/portal/security/passkeys', ['setUpId' => 'aSetUpOfThisBrowser0001', 'name' => 'Work key', 'answer' => self::ANSWER]);

        $answer->assertSessionHas(AdminFeedback::REFUSAL.'.form', 'addPasskey');
        $this->assertStringNotContainsString(self::ANSWER, serialize($this->app->make(Session::class)->all()));
        $answer->assertRedirect('http://localhost/portal/security/passkeys');
        $page = $this->get('/portal/security/passkeys');
        $page->assertSee('data-testid="refusal"', false)->assertSee('That did not work. Begin again.')->assertSee('Give it a shorter name.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="passkeyName" name="name"\s+value="Work key"/', (string) $page->getContent());
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/reauthenticationRequests'));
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

        $again = $this->sendThroughReauthentication('DELETE', '/api/v1/people/'.$this->personId.'/passkeys/'.$passkey, 204, null, '/portal/security/passkeys', 'DELETE', '/portal/security/passkeys/'.$passkey, [], 'removePasskey', ['personId' => $this->personId, 'passkeyId' => $passkey]);

        $again->assertRedirect('http://localhost/portal/security/passkeys');
        $this->get('/portal/security/passkeys')->assertSee('The passkey or security key was removed. It no longer signs you in.');
    }

    public function test_a_passkey_the_api_does_not_find_comes_back_in_its_words(): void
    {
        $this->signInAsMember();
        $this->scriptFactors([]);
        $passkey = A::id('someoneElsesPasskey');
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/passkeys/'.$passkey, 404, A::refusal('notFound', 'There is no such passkey.'));

        $answer = $this->from('/portal/security/passkeys')->delete('/portal/security/passkeys/'.$passkey);

        $answer->assertSessionHas(AdminFeedback::REFUSAL.'.form', 'passkeys');
        $this->assertBackWithRefusal($answer, 'http://localhost/portal/security/passkeys', 'There is no such passkey.');
    }

    /**
     * Answer the person's second factors with these passkeys and no app, whenever they are read.
     *
     * @param  list<array<string, mixed>>  $passkeys  The passkeys, as the API lists them.
     */
    private function scriptFactors(array $passkeys): void
    {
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
        return ['id' => A::id($word), 'etag' => '"r985048d42afe19020b15682a3f8448e6"', 'name' => $name, 'origin' => $origin, 'worksHere' => $worksHere, 'createdAt' => A::MOMENT, 'lastUsedAt' => null];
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
