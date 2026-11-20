<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\EnvironmentName;
use App\Services\Api\ApiCallLog;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Api\ApiCallDetail;
use App\Support\FrontendWiring;
use App\Support\Hardware\HardwareKeys;
use App\Support\SignIn\TokenGrant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Http;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The key of the hardware that a browser is (docs/design.md HW-13, SEC-18, SEC-19, LOG-3), through the
 * frontend's own transport whole, over a faked HTTP client, so each test reads the headers every call
 * really sent. The key the set-up is answered with is kept in the session, encrypted, under a new
 * session id, and the browser holds only the cookie that names the session. Every call for the hardware
 * carries the key in `MH-Hardware-Key` beside the frontend's own key, with the browser's address and
 * the request's id, and never a person's token, also where a person is signed in on the browser. The key
 * is in no page, no cookie, no log line, no error and nothing the development bar keeps. An answer of
 * `noCredential` forgets it.
 */
final class HardwareKeyTest extends TestCase
{
    /** The address of the browser that is the screen. */
    private const string BROWSER = '203.0.113.7';

    /** The token of a person signed in on the same browser. */
    private const string PERSON_TOKEN = 'theTokenOfAPersonSignedInOnTheScreen';

    /** The hardware's key, as the server hands it out. */
    private string $key;

    /** The frontend's log. */
    private MemoryLogger $log;

    /** @var array<string, array{int, mixed}> The answer of each path, by its end. */
    private array $answers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->key = 'mhk_'.bin2hex(random_bytes(8)).'_'.bin2hex(random_bytes(16));
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->withServerVariables(['REMOTE_ADDR' => self::BROWSER]);
        $this->answers = [
            '/hardwareKeys' => [201, HardwarePagesTest::handedOut($this->key)],
            '/integrationKeys/current' => [200, HardwarePagesTest::current()],
            '/presences' => [200, A::list([HardwarePagesTest::presence('Robin T.')])],
            '/organization' => [200, A::organization('UTC')],
            '/tokens/current' => [200, A::currentToken(A::id('signedIn'), A::id('thisBrowser'), [], 'Sample Member')],
        ];
        Http::fake(fn (SentRequest $sent): PromiseInterface => $this->answered($sent));
    }

    public function test_setting_up_keeps_the_key_in_the_session_encrypted_under_a_new_id_and_the_browser_holds_only_the_cookie(): void
    {
        $this->get('/hardware/setUp')->assertOk();
        $before = $this->app->make('session.store')->getId();

        $answer = $this->post('/hardware/setUp', ['code' => 'ab2c3def4ghj']);

        $answer->assertRedirect('/hardware');
        self::assertTheOneCookieNamesASession($answer);
        $this->assertStringNotContainsString($this->key, (string) $answer->getContent());
        $this->assertStringNotContainsString($this->key, (string) json_encode($answer->headers->all()));
        $session = $this->app->make('session.store');
        $this->assertNotSame($before, $session->getId(), 'The browser is given a new session id.');
        $this->assertSame($this->key, $this->app->make(HardwareKeys::class)->key());
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $stored = (string) $session->getHandler()->read($session->getId());
        $this->assertNotSame('', $stored, 'The session was written.');
        $this->assertStringNotContainsString($this->key, $stored, 'The store holds it encrypted.');
        $this->assertStringContainsString($this->key, (string) $session->getEncrypter()->decrypt($stored));
        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/hardwareKeys') && $sent['code'] === 'mhs_AB2C3DEF4GHJ');
    }

    public function test_the_set_up_is_sent_with_the_frontends_key_and_the_code_alone_with_a_person_signed_in_on_the_browser(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::PERSON_TOKEN, 'renewalValue', time() + 600))->toArray()]);

        $this->post('/hardware/setUp', ['code' => 'ab2c3def4ghj'])->assertRedirect('/hardware');

        $front = $this->app->make(FrontendWiring::class)->frontendKey();
        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/hardwareKeys') && $sent->header('MH-Integration-Key') === [$front]
            && $sent->header('MH-Caller-Address') === [self::BROWSER] && ! $sent->hasHeader('Authorization') && ! $sent->hasHeader('MH-Hardware-Key'));
        $this->assertSame($this->key, $this->app->make(HardwareKeys::class)->key());
        $this->assertSame(self::PERSON_TOKEN, $this->app->make(SessionSignInStore::class)->grant()?->accessToken, 'The person stays signed in, apart.');
    }

    public function test_every_call_for_the_hardware_carries_its_key_the_frontends_key_and_the_browsers_address_and_no_token_with_or_without_a_person_signed_in(): void
    {
        foreach ([false, true] as $signedIn) {
            $session = [HardwareKeys::SESSION => HardwarePagesTest::kept($this->key)];
            if ($signedIn) {
                $session[SessionSignInStore::GRANT] = (new TokenGrant(self::PERSON_TOKEN, 'renewalValue', time() + 600))->toArray();
            }
            $this->withSession($session);

            $this->get('/hardware')->assertOk()->assertSee('Robin T.');

            $front = $this->app->make(FrontendWiring::class)->frontendKey();
            foreach (['/integrationKeys/current', '/presences', '/organization'] as $end) {
                Http::assertSent(fn (SentRequest $sent): bool => str_ends_with((string) parse_url($sent->url(), PHP_URL_PATH), $end)
                    && $sent->header('MH-Hardware-Key') === [$this->key] && $sent->header('MH-Integration-Key') === [$front]
                    && $sent->header('MH-Caller-Address') === [self::BROWSER] && $sent->hasHeader('MH-Request-Id') && ! $sent->hasHeader('Authorization'));
            }
            Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization'));
            Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('MH-Browser-Session'));
        }
    }

    public function test_the_key_is_in_no_page_no_log_line_and_no_error_whatever_the_server_answers(): void
    {
        $this->withSession([HardwareKeys::SESSION => HardwarePagesTest::kept($this->key)]);
        $pages = [(string) $this->get('/hardware')->getContent(), (string) $this->get('/hardware/setUp')->getContent()];
        $this->answers['/integrationKeys/current'] = [500, '<html>The web server failed</html>'];
        $pages[] = (string) $this->get('/hardware')->getContent();
        $this->answers['/integrationKeys/current'] = [200, HardwarePagesTest::current()];
        $this->answers['/presences'] = [403, A::refusal('addressNotAllowed', 'This screen works only from inside the building.')];
        $pages[] = (string) $this->get('/hardware')->getContent();

        $this->assertStringContainsString('This screen works only from inside the building.', $pages[3]);
        foreach ($pages as $at => $page) {
            $this->assertStringNotContainsString($this->key, $page, "Page {$at} holds no key.");
        }
        $this->assertNotSame([], $this->log->entries());
        $this->assertStringNotContainsString($this->key, (string) json_encode($this->log->entries()), 'No log line holds the key.');
        $file = getenv('MH_LOG_FILE');
        $this->assertIsString($file);
        $this->assertStringNotContainsString($this->key, (string) @file_get_contents($file), 'The log file holds no key.');
    }

    public function test_what_the_development_bar_keeps_of_a_call_for_the_hardware_hides_the_key(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->withSession([HardwareKeys::SESSION => HardwarePagesTest::kept($this->key)]);

        $page = (string) $this->get('/hardware')->assertOk()->getContent();

        $kept = $this->app->make(ApiCallLog::class)->kept();
        $this->assertNotSame([], $kept, 'The calls are kept to be opened.');
        $text = (string) json_encode(array_map(static fn (ApiCallDetail $detail): array => $detail->toArray(), $kept));
        $this->assertStringContainsString('MH-Hardware-Key', $text, 'The header is listed as sent.');
        $this->assertStringNotContainsString($this->key, $text, 'Its value is hidden.');
        $this->assertStringNotContainsString($this->key, $page, 'The bar draws no key.');
    }

    public function test_an_answer_of_no_credential_forgets_the_key_and_the_next_load_shows_the_set_up_page(): void
    {
        foreach (['/integrationKeys/current', '/presences'] as $refusing) {
            $this->answers['/integrationKeys/current'] = [200, HardwarePagesTest::current()];
            $this->answers['/presences'] = [200, A::list([])];
            $this->answers[$refusing] = [401, A::refusal('noCredential', 'This key is not one the system takes.')];
            $this->withSession([HardwareKeys::SESSION => HardwarePagesTest::kept($this->key)]);

            $this->get('/hardware')->assertRedirect('/hardware/setUp');

            $this->assertNull($this->app->make(HardwareKeys::class)->key(), "Refused at {$refusing}, the key is forgotten.");
            $this->assertNull(session(HardwareKeys::SESSION));
            $this->get('/hardware/setUp')->assertOk()->assertSee('name="code"', false);
        }
    }

    /**
     * The scripted answer for a call.
     *
     * @param  SentRequest  $sent  The call.
     */
    private function answered(SentRequest $sent): PromiseInterface
    {
        $path = (string) parse_url($sent->url(), PHP_URL_PATH);
        foreach ($this->answers as $end => [$status, $body]) {
            if (str_ends_with($path, $end)) {
                return Http::response($body, $status);
            }
        }

        return Http::response(A::refusal('notFound', 'Not scripted.'), 404);
    }
}
