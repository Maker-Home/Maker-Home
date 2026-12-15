<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ContractAnswers;
use Tests\TestCase;

/**
 * The base of the admin screens' tests: a person signed in, and the API answering as the contract
 * describes, each operation by its method and path. The calls go through the whole frontend
 * and its real transport, and only Laravel's HTTP client is faked, so the key, the token and the stated
 * address travel as in production and every call is recorded with its query and body.
 *
 * Every answer scripted is one the contract gives ({@see ContractAnswers}), or the test fails as it
 * scripts it. An answer scripted for an operation is given to its calls in order, the last one again to
 * every call after it. A call nothing was scripted for is answered as not found and fails the test.
 */
abstract class SystemScreenTestCase extends TestCase
{
    /** The API's address in a test run (Tests\TestRun). */
    protected const string API = 'https://api.mh.test';

    /** The person signed in. */
    protected const string PERSON_ID = 'Person0000000000000000001';

    /** @var array<string, list<array{0: int, 1: string}>> The answers scripted, by method and path. */
    private array $responses = [];

    /** @var list<string> The calls nothing was scripted for. */
    private array $unscripted = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn (SentRequest $request): PromiseInterface => $this->respondTo($request));
    }

    /**
     * Every call a page made was one the test scripted.
     */
    #[\Override]
    protected function assertPostConditions(): void
    {
        $this->assertSame([], $this->unscripted, 'Every call the page made was one the test scripted.');
    }

    /**
     * Script the API's answer to an operation.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The status.
     * @param  array<array-key, mixed>|null  $body  The JSON body; null for none.
     */
    protected function respond(string $method, string $path, int $status, ?array $body = null): void
    {
        $json = $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR);
        ContractAnswers::assertGiven($method, $path, $status, $json);
        $this->responses[$method.' '.$path][] = [$status, $json];
    }

    /**
     * Script a refusal, in the API's envelope.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  int  $status  Its status.
     * @param  string  $code  Its code.
     * @param  string  $message  The sentence for the person.
     * @param  array<string, string>  $fields  The fields at fault.
     */
    protected function refuse(string $method, string $path, int $status, string $code, string $message = 'That was refused.', array $fields = []): void
    {
        $this->respond($method, $path, $status, ['error' => [
            'code' => $code,
            'message' => $message,
            'devMessage' => 'For the developer only: never shown.',
            'fields' => $fields === [] ? new \stdClass : $fields,
        ]]);
    }

    /**
     * Sign a person in who holds the permissions given, as the read of who is calling answers them.
     *
     * @param  PermissionKey  ...$permissions  What their roles give.
     */
    protected function signInHolding(PermissionKey ...$permissions): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('theAccessToken', 'theRefreshToken', time() + 600))->toArray()]);
        $this->respond('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"r7f90d22a7da949ea890c14d0aee0e0fc"',
            'person' => ['id' => self::PERSON_ID, 'etag' => '"rd9f7cffb0ede7f154af3180ef5dfb137"', 'name' => AdminScreenTestCase::ACCOUNT_NAME],
            'signInAddress' => AdminScreenTestCase::ACCOUNT_ADDRESS,
            'grantedPermissions' => array_map(static fn (PermissionKey $permission): string => $permission->value, array_values($permissions)),
            'clientId' => 'Client0000000000000000001',
            'personalTokenId' => null,
            'scopes' => ['everything'],
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
            'signInSessionId' => 'Session000000000000000001',
            'factors' => [],
            'rolePowersLive' => true,
            'rolePowersUntil' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
            'teaching' => false,
            'schedulesSessions' => false,
            'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ]);
    }

    /**
     * Assert that a page draws every control a person lacks the permission for, disabled, in place of
     * leaving it out (docs/codingStandards.md, Pages), as {@see AdminScreenTestCase::assertControlsDisabledNotLeftOut()}
     * does for the screens scripted that way: the page is drawn twice, from answers scripted afresh
     * before each, for a person who holds every permission there is and then for one who holds the
     * page's view permissions alone, each drawing with its controllers made afresh. Each control the
     * first drawing names by its `data-testid` is in the second too, but those that go with a record or a
     * field the person is not shown (SEC-10).
     *
     * @param  string  $url  The page's address.
     * @param  list<PermissionKey>  $viewPermissions  The permissions that open the page.
     * @param  \Closure(): void  $script  Scripts the API's answers for one drawing of the page.
     * @param  list<string>  $leftOutWithTheirRecord  The `data-testid`s of the controls left out with their record or field.
     */
    protected function assertControlsDisabledNotLeftOut(string $url, array $viewPermissions, \Closure $script, array $leftOutWithTheirRecord = []): void
    {
        $pages = [];
        foreach ([PermissionKey::cases(), $viewPermissions] as $permissions) {
            $this->responses = [];
            $this->app->forgetScopedInstances();
            foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
            $this->signInHolding(...$permissions);
            $script();
            $pages[] = (string) $this->get($url)->assertOk()->getContent();
        }

        self::assertSame([], AdminScreenTestCase::controlsLeftOut($pages[0], $pages[1], $leftOutWithTheirRecord), 'Each of these is left out for want of a permission, where it should be drawn disabled.');
    }

    /**
     * Script the admin home's own calls: the person has no task lists to work and no metric to show.
     */
    protected function homeWithNoTaskLists(): void
    {
        $this->respond('GET', '/api/v1/taskLists', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/metrics', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
    }

    /**
     * Script the organization, in a time zone of its own.
     *
     * @param  string  $timeZone  Its time zone.
     */
    protected function organizationIn(string $timeZone = 'America/New_York'): void
    {
        $this->respond('GET', '/api/v1/organization', 200, ['etag' => '"r7ec87d1fd295c01f777a5ff1ca060b13"', 'name' => 'Sample organization', 'timeZone' => $timeZone, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
    }

    /**
     * Script the API's answer that the operation needs a reauthentication, the reauthentication begun for the dialog,
     * and the reauthentication given.
     *
     * @param  string  $method  The operation's method.
     * @param  string  $path  The operation's path.
     */
    protected function reauthenticationNeededFor(string $method, string $path): void
    {
        $this->refuse($method, $path, 403, 'reauthenticationNeeded', 'Please prove it is you again before doing this.');
        $this->respond('POST', '/api/v1/frontendReauthentications', 200, [
            'id' => 'Proof0000000000000000001',
            'etag' => '"racf35e76ee9da46fcc7d550ed624c2c5"',
            'action' => 'Change a setting.',
            'records' => [],
            'ways' => ['authenticatorCode', 'recoveryCode'],
            'passwordInUse' => false,
            'passkeyOptions' => null,
            'elsewhere' => false,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 300),
        ]);
        $this->respond('POST', '/api/v1/frontendReauthentications/Proof0000000000000000001/answers', 204);
    }

    /**
     * Answer the dialog that was drawn last with a code, for a page that only reads: the reauthentication is given
     * at `/confirm`, and the answer is the way back to the page.
     *
     * @return TestResponse<Response> The answer to the dialog's answer.
     */
    protected function comeBackFromTheReauthenticationPage(): TestResponse
    {
        $waiting = session(Reauthentications::SESSION_KEY);
        $this->assertIsArray($waiting, 'A page waits for its dialog.');
        $state = array_key_last($waiting);
        $this->assertIsString($state);
        $this->assertSame('GET', $waiting[$state]['method'] ?? null, 'What waits is a page, whose dialog answers at /confirm.');

        return $this->post(Reauthentications::PAGE_ANSWER_PATH, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);
    }

    /**
     * Answer the dialog that was drawn last with a code, at the form's own address: the reauthentication is given
     * and the form sent again in that one request.
     *
     * @param  string  $action  The form's address.
     * @param  string  $method  The form's method.
     * @return TestResponse<Response> The answer to the dialog's answer, which sent the form.
     */
    protected function sendAgainAfterTheReauthentication(string $action, string $method = 'POST'): TestResponse
    {
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'A dialog was drawn.');
        $this->assertSame($action, $dialog['sendTo'], 'The dialog\'s answer goes to the form\'s own address.');

        return $this->call($method, $action, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);
    }

    /**
     * The calls made to an operation, in order.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @return list<SentRequest>
     */
    protected function sent(string $method, string $path): array
    {
        $calls = [];
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === $method && parse_url($request->url(), PHP_URL_PATH) === $path) {
                $calls[] = $request;
            }
        }

        return $calls;
    }

    /**
     * The query of a call, by field.
     *
     * @param  SentRequest  $request  The call.
     * @return array<array-key, mixed>
     */
    protected static function queryOf(SentRequest $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * The JSON body of a call.
     *
     * @param  SentRequest  $request  The call.
     * @return array<array-key, mixed>
     */
    protected static function bodyOf(SentRequest $request): array
    {
        $body = json_decode($request->body(), true);

        return is_array($body) ? $body : [];
    }

    /**
     * Assert the page carries nothing inline and no colour of its own.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    protected static function assertNothingInline(TestResponse $response): void
    {
        $html = (string) $response->getContent();
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        self::assertStringNotContainsString('For the developer only', $html, 'The developer\'s message is never shown.');
    }

    /**
     * The answer to one call: the next scripted for its operation.
     *
     * @param  SentRequest  $request  The call.
     */
    private function respondTo(SentRequest $request): PromiseInterface
    {
        $key = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
        if ($key === 'GET /api/v1/organization' && ! isset($this->responses[$key])) {
            return Http::response(['etag' => '"r7ec87d1fd295c01f777a5ff1ca060b13"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization'], 200);
        }
        if (! str_starts_with($request->url(), self::API.'/') || ! isset($this->responses[$key])) {
            $this->unscripted[] = $key;

            return Http::response(['error' => ['code' => 'notFound', 'message' => 'Not scripted.', 'devMessage' => 'Not scripted.', 'fields' => new \stdClass]], 404);
        }
        $answer = count($this->responses[$key]) > 1 ? array_shift($this->responses[$key]) : $this->responses[$key][0];

        return Http::response($answer[1], $answer[0], ['Content-Type' => 'application/json']);
    }
}
