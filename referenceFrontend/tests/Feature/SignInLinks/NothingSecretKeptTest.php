<?php

declare(strict_types=1);

namespace Tests\Feature\SignInLinks;

use App\ApiClient\ApiTransport;
use Illuminate\Http\Client\Response;
use Illuminate\Session\EncryptedStore;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response as PageResponse;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A link's secret and a typed password pass through the pages of an emailed link and are kept nowhere
 * (docs/design.md LOG-3, SEC-18, SEC-19, D199): not in the session's entry as it is written to its
 * store, not in the log, not in an exception as it is reported, and not in a page drawn after, whether
 * the server answered, refused, or the call failed. A failure is drawn as the plain error page with
 * debug on.
 */
final class NothingSecretKeptTest extends TestCase
{
    /** A link's secret, as it arrives in the landing's query. */
    private const string SECRET = 'aLinksSecretNeverKeptAnywhere0123456789x';

    /** A typed password. */
    private const string PASSWORD = 'aTypedPasswordNeverKeptAnywhere';

    /** The frontend's log. */
    private MemoryLogger $log;

    public function test_a_link_opened_leaves_its_secret_nowhere(): void
    {
        $api = $this->scripted()->answer('POST', '/api/v1/frontendSignIns/openedLinks', 200, [
            'kind' => 'signIn', 'name' => 'Sample Member', 'signInAddress' => 'member@example.org', 'replaces' => null,
            'leastLength' => null, 'suggestedLength' => null, 'secondFactorFirst' => false,
        ]);

        $landing = $this->get('/signIn/link?secret='.self::SECRET);
        $page = $this->get('/signIn/emailedLink');

        $this->assertSame(['secret' => self::SECRET], $api->calls[0]['body'], 'The secret was passed on.');
        $this->assertStringContainsString('Sample Member', $this->storedEntry(), 'The stored entry is the one read.');
        $this->assertKeptNowhere(self::SECRET, $landing, $page);
    }

    public function test_a_link_refused_leaves_its_secret_nowhere(): void
    {
        $this->scripted()
            ->answer('POST', '/api/v1/frontendSignIns/openedLinks', 422, A::refusal('linkNotWorking', 'This link does not work.'))
            ->answer('POST', '/api/v1/frontendSignIns/openedLinks', 429, A::refusal('overLimit', 'Wait a minute and try again.'));

        $first = $this->get('/signIn/link?secret='.self::SECRET);
        $second = $this->get('/signIn/link?secret='.self::SECRET);
        $page = $this->get('/signIn/linkNotWorking');

        $this->assertKeptNowhere(self::SECRET, $first, $second, $page);
    }

    public function test_a_link_whose_call_fails_is_the_plain_error_page_with_debug_on_and_leaves_its_secret_nowhere(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(ApiTransport::class, self::failing());

        $landing = $this->get('/signIn/link?secret='.self::SECRET);

        $landing->assertStatus(500)->assertSee('data-testid="errorPage"', false)->assertDontSee('The API failed in a test.');
        $this->assertNotSame([], $this->log->entries(), 'The failure was reported.');
        $this->assertKeptNowhere(self::SECRET, $landing);
    }

    public function test_a_password_set_or_refused_is_kept_nowhere_and_never_put_back(): void
    {
        $api = $this->scripted()
            ->answer('POST', '/api/v1/frontendSignIns/newPasswords', 400, A::refusal('malformed', 'The password is not one the account takes.', ['password' => 'Use at least 15 characters.']))
            ->answer('POST', '/api/v1/frontendSignIns/newPasswords', 200, ['state' => 'signedIn']);

        $refused = $this->post('/signIn/newPassword', ['password' => self::PASSWORD]);
        $drawn = $this->get('/signIn/newPassword');
        $set = $this->post('/signIn/newPassword', ['password' => self::PASSWORD]);

        $this->assertCount(2, $api->calls);
        $this->assertSame([], $this->app['session.store']->getOldInput());
        $this->assertKeptNowhere(self::PASSWORD, $refused, $drawn, $set);
    }

    public function test_a_password_whose_call_fails_is_the_plain_error_page_with_debug_on_and_is_kept_nowhere(): void
    {
        config(['app.debug' => true]);
        $this->app->instance(ApiTransport::class, self::failing());

        $failed = $this->post('/signIn/newPassword', ['password' => self::PASSWORD]);

        $failed->assertStatus(500)->assertSee('data-testid="errorPage"', false);
        $this->assertKeptNowhere(self::PASSWORD, $failed);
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
        $this->assertStringNotContainsString($value, $this->logged());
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
        $api = new ScriptedApi;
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
