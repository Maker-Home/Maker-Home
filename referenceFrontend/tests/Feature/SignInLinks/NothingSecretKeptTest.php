<?php

declare(strict_types=1);

namespace Tests\Feature\SignInLinks;

use App\ApiClient\ApiTransport;
use App\Services\SignIn\LinkPages;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\OpenedLink;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\Client\Response;
use Illuminate\Session\EncryptedStore;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response as PageResponse;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;
use Tests\Support\ReportedFailures;
use Tests\Support\RespondsTogetherInTurn;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A link's secret and a typed password pass through the pages of an emailed link and are kept nowhere
 * (docs/design.md LOG-3, SEC-18, SEC-19, D199): not in the session's entry as it is written to its
 * store, not in the log, not in an exception as it is reported with its arguments ({@see ReportedFailures}),
 * and not in a page drawn after, whether the server answered, refused, or the call failed. A landing whose
 * call failed draws no page at the secret's address, for a person signed in or not; a new password whose
 * call failed is the plain error page with debug on.
 */
final class NothingSecretKeptTest extends TestCase
{
    /** A link's secret, as it arrives in the landing's query. */
    private const string SECRET = 'aLinksSecretNeverKeptAnywhere0123456789x';

    /** A typed password. */
    private const string PASSWORD = 'aTypedPasswordNeverKeptAnywhere';

    /** The id of the reset link's opening the new password form was drawn for. */
    private const string OPENING = '0SampleOpening00000000';

    /** The frontend's log. */
    private MemoryLogger $log;

    public function test_a_link_opened_leaves_its_secret_nowhere(): void
    {
        $api = $this->scripted()->respond('POST', '/api/v1/frontendSignIns/openedLinks', 200, [
            'type' => 'signIn', 'name' => 'Sample Member', 'signInAddress' => 'member@example.org', 'replaces' => null,
            'minPasswordLength' => null, 'suggestedPasswordLength' => null, 'secondFactorFirst' => false, 'address' => null, 'messagesMove' => false, 'openingId' => '0SampleOpening00000000',
        ]);

        $landing = $this->get('/signIn/link?secret='.self::SECRET);
        $page = $this->get('/signIn/emailedLink');

        $this->assertSame(['secret' => self::SECRET], $api->calls[0]['body'], 'The secret was passed on.');
        $this->assertStringContainsString('Sample Member', $this->storedEntry(), 'The stored entry is the one read.');
        $this->assertKeptNowhere(self::SECRET, $landing, $page);
    }

    public function test_a_link_that_signs_nobody_in_opened_and_pressed_leaves_its_secret_nowhere(): void
    {
        $links = ['signInAddress' => ['/signIn/confirmAddress', 'signInAddressConfirmations'], 'undoSignInAddress' => ['/signIn/undoAddress', 'signInAddressUndos'], 'messageAddress' => ['/signIn/confirmMessageAddress', 'messageAddressConfirmations']];
        $api = $this->scripted();
        foreach ($links as $type => [, $operation]) {
            $api->respond('POST', '/api/v1/frontendSignIns/openedLinks', 200, [
                'type' => $type, 'name' => null, 'signInAddress' => null, 'replaces' => null, 'minPasswordLength' => null, 'suggestedPasswordLength' => null,
                'secondFactorFirst' => false, 'address' => 'sample@example.org', 'messagesMove' => false, 'openingId' => self::OPENING,
            ])->respond('POST', '/api/v1/frontendSignIns/'.$operation, 204);
        }

        $drawn = [];
        foreach ($links as [$path]) {
            $drawn[] = $this->get('/signIn/link?secret='.self::SECRET);
            $drawn[] = $this->get($path)->assertOk()->assertSee('name="openingId" value="'.self::OPENING.'"', false);
            $drawn[] = $this->post($path, [OpenedLink::FIELD => self::OPENING])->assertStatus(303);
        }

        $this->assertCount(3, $api->callsTo('POST', '/api/v1/frontendSignIns/openedLinks'));
        foreach ($api->callsTo('POST', '/api/v1/frontendSignIns/openedLinks') as $call) {
            $this->assertSame(['secret' => self::SECRET], $call['body'], 'The secret was passed on.');
        }
        foreach ($links as [, $operation]) {
            $this->assertSame(['openingId' => self::OPENING], $api->callsTo('POST', '/api/v1/frontendSignIns/'.$operation)[0]['body'] ?? null, 'The press was passed on, naming the opening alone.');
        }
        $this->assertKeptNowhere(self::SECRET, ...$drawn);
    }

    public function test_a_link_refused_leaves_its_secret_nowhere(): void
    {
        $this->scripted()
            ->respond('POST', '/api/v1/frontendSignIns/openedLinks', 422, A::refusal('linkNotWorking', 'This link does not work.'))
            ->respond('POST', '/api/v1/frontendSignIns/openedLinks', 429, A::refusal('overLimit', 'Wait a minute and try again.'));

        $first = $this->get('/signIn/link?secret='.self::SECRET);
        $second = $this->get('/signIn/link?secret='.self::SECRET);
        $page = $this->get('/signIn/linkNotWorking');

        $this->assertKeptNowhere(self::SECRET, $first, $second, $page);
    }

    public function test_a_link_whose_call_fails_draws_no_page_at_its_address_and_leaves_its_secret_nowhere_with_debug_on(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(ApiTransport::class, self::failing());

        $landing = ReportedFailures::keepingArguments(fn (): TestResponse => $this->get('/signIn/link?secret='.self::SECRET));
        $page = $this->get('/signIn/linkNotWorking');

        $landing->assertStatus(303)->assertHeader('Location', '/signIn/linkNotWorking');
        $page->assertOk()->assertSee(LinkPages::LANDING_FAILED)->assertDontSee('The API failed in a test.');
        $this->assertStringContainsString('The API failed in a test.', ReportedFailures::in($this->log->entries()), 'The failure was reported.');
        $this->assertKeptNowhere(self::SECRET, $landing, $page);
    }

    public function test_a_link_that_is_refused_or_fails_for_a_person_signed_in_keeps_its_address_out_of_every_link_and_the_session(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);
        $this->scripted()->respond('POST', '/api/v1/frontendSignIns/openedLinks', 403, A::refusal('permissionMissing', 'This site may not do that.', [], 'system.signIn.pass'));

        $refused = $this->get('/signIn/link?secret='.self::SECRET);
        $keyPage = $this->get('/signIn/linkNotWorking');
        $failed = $this->get('/signIn/link?secret='.self::SECRET);
        $page = $this->get('/signIn/linkNotWorking');

        $refused->assertStatus(303)->assertHeader('Location', '/signIn/linkNotWorking');
        $keyPage->assertStatus(503)->assertSee('data-testid="keyMayNotSignIn"', false);
        $failed->assertStatus(303)->assertHeader('Location', '/signIn/linkNotWorking');
        $page->assertOk()->assertSee(LinkPages::LANDING_FAILED)->assertSee('data-testid="signInAndSecurity"', false);
        $this->assertKeptNowhere(self::SECRET, $refused, $keyPage, $failed, $page);
    }

    public function test_a_password_set_or_refused_is_kept_nowhere_and_never_put_back(): void
    {
        $api = $this->scripted()
            ->respond('POST', '/api/v1/frontendSignIns/newPasswords', 400, A::refusal('invalidArgument', 'The password is not one the account takes.', ['password' => 'Use at least 15 characters.']))
            ->respond('POST', '/api/v1/frontendSignIns/newPasswords', 200, ['state' => 'signedIn']);
        $this->withAResetLinkOpen();

        $refused = $this->post('/signIn/newPassword', ['password' => self::PASSWORD, OpenedLink::FIELD => self::OPENING]);
        $drawn = $this->get('/signIn/newPassword');
        $set = $this->post('/signIn/newPassword', ['password' => self::PASSWORD, OpenedLink::FIELD => self::OPENING]);

        $this->assertCount(2, $api->callsBesideTheOrganization());
        $this->assertSame([], $this->app['session.store']->getOldInput());
        $this->assertKeptNowhere(self::PASSWORD, $refused, $drawn, $set);
    }

    public function test_a_password_whose_call_fails_is_the_plain_error_page_with_debug_on_and_is_kept_nowhere(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(ApiTransport::class, self::failing());
        $this->withAResetLinkOpen();

        $failed = ReportedFailures::keepingArguments(fn (): TestResponse => $this->post('/signIn/newPassword', ['password' => self::PASSWORD, OpenedLink::FIELD => self::OPENING]));

        $failed->assertStatus(500)->assertSee('data-testid="errorPage"', false);
        $this->assertStringContainsString(ReportedFailures::HIDDEN, ReportedFailures::in($this->log->entries()), 'The trace keeps arguments, and the body\'s is hidden.');
        $this->assertKeptNowhere(self::PASSWORD, $failed);
    }

    /**
     * A reset link opened in this browser, as its landing keeps it, with its opening's id.
     */
    private function withAResetLinkOpen(): void
    {
        $this->withSession([LinkPages::OPENED => (new OpenedLink('passwordReset', 'Sample Member', null, null, 15, null, self::OPENING))->toArray()]);
    }

    /**
     * The value is in no page drawn, no entry of the log, the session's entry as stored, nor the
     * session's flashed fields.
     *
     * @param  string  $value  The secret.
     * @param  TestResponse<PageResponse>  ...$pages  The pages drawn.
     */
    private function assertKeptNowhere(string $value, TestResponse ...$pages): void
    {
        foreach ($pages as $page) {
            $this->assertStringNotContainsString($value, (string) $page->getContent());
            $this->assertStringNotContainsString($value, (string) $page->headers);
        }
        $this->assertStringNotContainsString($value, $this->logged().ReportedFailures::in($this->log->entries()));
        $this->assertStringNotContainsString($value, $this->storedEntry());
        $this->assertStringNotContainsString($value, serialize($this->app['session.store']->all()));
    }

    /**
     * Every entry of the log as text, an exception as it is reported with its trace.
     */
    private function logged(): string
    {
        $text = '';
        foreach ($this->log->entries() as $entry) {
            $text .= $entry['message']."\n";
            foreach ($entry['context'] as $field => $value) {
                $text .= $field.': '.($value instanceof \Throwable ? (string) $value : print_r($value, true))."\n";
            }
        }

        return $text;
    }

    /**
     * The session's entry as it was written to its store, decrypted.
     */
    private function storedEntry(): string
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $stored = $session->getHandler()->read($session->getId());
        if ($stored === false || $stored === '') {
            return '';
        }
        $entry = $session->getEncrypter()->decrypt($stored);
        $this->assertIsString($entry);

        return $entry;
    }

    /**
     * The API, scripted, bound in place of the real one.
     */
    private function scripted(): ScriptedApi
    {
        $api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization());
        $this->app->instance(ApiTransport::class, $api);

        return $api;
    }

    /**
     * A transport whose every call fails as a bug would.
     */
    private static function failing(): ApiTransport
    {
        return new class implements ApiTransport
        {
            use RespondsTogetherInTurn;

            /**
             * Fail.
             *
             * @param  string  $method  The HTTP method.
             * @param  string  $path  The path.
             * @param  array<string, string>  $query  The query's fields.
             * @param  array<string, mixed>|string|null  $body  The body.
             * @param  array<string, string>  $headers  The operation's headers.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
            {
                throw new \RuntimeException('The API failed in a test.');
            }
        };
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }
}
