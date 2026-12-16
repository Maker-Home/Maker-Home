<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\ApiClient\ApiTransport;
use App\Contracts\RandomSource;
use App\Services\Api\BrowserHandle;
use App\Support\SignIn\PendingSignIn;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\FixedRandomSource;
use Tests\Support\MemoryLogger;
use Tests\Support\ReportedFailures;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A password typed on the sign-in form, the one-time code the server gives and the browser's handle pass
 * through the frontend and are kept nowhere (docs/design.md LOG-3, SEC-19, D199): not in the session's
 * stored entry, not in the log, not in an exception as it is reported or its trace, and not on the page
 * drawn, for a sign-in that works, one that is refused, one whose call throws and one whose exchange at
 * the token address throws, each with debug on. A failure is searched as a report that keeps arguments
 * would show it ({@see ReportedFailures}), so a mark taken off would be seen.
 */
final class SignInFormKeepsNoSecretTest extends TestCase
{
    private const string PASSWORD = 'theTypedPasswordNeverKept';

    private const string CODE = 'theOneTimeCodeNeverKept';

    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    private const string NEW_HANDLE = 'aNewBrowserHandleOfFortyLettersAndDig456';

    private ScriptedApi $api;

    private MemoryLogger $log;

    public function test_a_sign_in_that_works_keeps_no_password_and_no_code(): void
    {
        Http::fake(['https://api.mh.test/oauth/token' => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue'])]);
        $this->api->respondWithHeaders('POST', '/api/v1/frontendSignIns/passwords', 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', '/api/v1/frontendSignIns/codes', 200, ['code' => self::CODE, 'secondFactorSetUpDue' => false]);

        $response = $this->sendThePassword();

        $response->assertRedirect('/portal');
        Http::assertSent(static fn (SentRequest $request): bool => $request['code'] === self::CODE);
        $this->assertKeptNowhere($response, [self::PASSWORD, self::CODE, self::HANDLE, self::NEW_HANDLE]);
    }

    public function test_a_refused_sign_in_keeps_no_password_and_draws_the_form_without_it(): void
    {
        $this->api->respond('POST', '/api/v1/frontendSignIns/passwords', 422, ['error' => ['code' => 'signInRefused', 'message' => 'That address and password do not go together.', 'devMessage' => 'Refused.', 'fields' => new \stdClass]]);
        $this->api->respond('POST', '/api/v1/frontendSignIns/passkeyChallenges', 200, A::passkeySignInChallenge());

        $response = $this->sendThePassword();

        $response->assertStatus(422)->assertSee('value="someone@example.org"', false);
        $this->assertKeptNowhere($response, [self::PASSWORD, self::HANDLE]);
    }

    public function test_a_call_that_throws_is_the_plain_error_page_and_its_report_carries_no_password(): void
    {
        $response = ReportedFailures::keepingArguments(fn (): TestResponse => $this->sendThePassword());

        $response->assertStatus(500)->assertSee('data-testid="errorPage"', false);
        $response->assertDontSee('Nothing is scripted');
        $reported = ReportedFailures::in($this->log->entries());
        $this->assertStringContainsString('Nothing is scripted', $reported, 'The failure is reported.');
        $this->assertStringContainsString(ReportedFailures::HIDDEN, $reported, 'The trace keeps arguments, and the password\'s is hidden.');
        $this->assertStringNotContainsString(self::PASSWORD, $reported, 'No frame of the trace carries the password.');
        $this->assertKeptNowhere($response, [self::PASSWORD, self::HANDLE]);
    }

    public function test_an_exchange_that_throws_reports_neither_the_code_nor_the_secret_it_was_made_with(): void
    {
        $this->app->instance(RandomSource::class, new FixedRandomSource);
        $verifier = PendingSignIn::start(new FixedRandomSource)->verifier;
        Http::fake(['https://api.mh.test/oauth/token' => static function (): never {
            throw new \RuntimeException('The token address broke in a test.');
        }]);
        $this->api->respondWithHeaders('POST', '/api/v1/frontendSignIns/passwords', 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', '/api/v1/frontendSignIns/codes', 200, ['code' => self::CODE, 'secondFactorSetUpDue' => false]);

        $response = ReportedFailures::keepingArguments(fn (): TestResponse => $this->sendThePassword());

        $response->assertStatus(500)->assertSee('data-testid="errorPage"', false);
        $reported = ReportedFailures::in($this->log->entries());
        $this->assertStringContainsString('The token address broke in a test.', $reported, 'The failure is reported.');
        $this->assertStringContainsString(ReportedFailures::HIDDEN, $reported, 'The trace keeps arguments, and the code\'s and the secret\'s are hidden.');
        $this->assertStringNotContainsString(self::CODE, $reported);
        $this->assertStringNotContainsString($verifier, $reported);
        $this->assertKeptNowhere($response, [self::PASSWORD, self::CODE, $verifier, self::HANDLE, self::NEW_HANDLE]);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => true]);
        $this->api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization());
        $this->app->instance(ApiTransport::class, $this->api);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    /**
     * Send the form, from a browser that holds a handle.
     *
     * @return TestResponse<Response>
     */
    private function sendThePassword(): TestResponse
    {
        return $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/sign-in/password', ['address' => 'someone@example.org', 'password' => self::PASSWORD]);
    }

    /**
     * None of the values is in the drawn page, the log or the session's stored entry.
     *
     * @param  TestResponse<Response>  $response  The answer drawn.
     * @param  list<string>  $values  The values.
     */
    private function assertKeptNowhere(TestResponse $response, array $values): void
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $entry = $session->getEncrypter()->decrypt((string) $session->getHandler()->read($session->getId()));
        $this->assertIsString($entry);
        $logged = print_r(array_map(static fn (array $entry): array => [$entry['message'], array_map(static fn (mixed $value): mixed => $value instanceof \Throwable ? $value->getMessage() : $value, $entry['context'])], $this->log->entries()), true)
            .ReportedFailures::in($this->log->entries());
        foreach ($values as $value) {
            $this->assertStringNotContainsString($value, (string) $response->getContent(), 'The page.');
            $this->assertStringNotContainsString($value, $logged, 'The log.');
            $this->assertStringNotContainsString($value, $entry, 'The session.');
        }
    }
}
