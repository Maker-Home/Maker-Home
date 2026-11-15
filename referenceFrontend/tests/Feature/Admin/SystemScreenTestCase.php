<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Home\ShowHome;
use App\Services\Admin\FreshProofs;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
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
    private array $answers = [];

    /** @var list<string> The calls nothing was scripted for. */
    private array $unscripted = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn (SentRequest $request): PromiseInterface => $this->answerTo($request));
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
    protected function answer(string $method, string $path, int $status, ?array $body = null): void
    {
        $json = $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR);
        ContractAnswers::assertGiven($method, $path, $status, $json);
        $this->answers[$method.' '.$path][] = [$status, $json];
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
        $this->answer($method, $path, $status, ['error' => [
            'code' => $code,
            'message' => $message,
            'devMessage' => 'For the developer only: never shown.',
            'fields' => $fields === [] ? new \stdClass : $fields,
        ]]);
    }

    /**
     * Sign a person in who holds the permissions given, as the API answers listPersonPermissions.
     *
     * @param  PermissionKey  ...$permissions  What their roles give.
     */
    protected function signInHolding(PermissionKey ...$permissions): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('theAccessToken', 'theRefreshToken', time() + 600))->toArray()]);
        $this->answer('GET', '/api/v1/tokens/current', 200, [
            'personId' => self::PERSON_ID,
            'clientId' => 'Client0000000000000000001',
            'personalTokenId' => null,
            'scope' => 'everything',
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
            'signInSessionId' => 'Session000000000000000001',
            'factors' => [],
            'rolePowersLive' => true,
            'rolePowersUntil' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
        ]);
        $this->answer('GET', '/api/v1/people/'.self::PERSON_ID, 200, AdminScreenTestCase::ownRecord(self::PERSON_ID));
        $this->answer('GET', '/api/v1/people/'.self::PERSON_ID.'/permissions', 200, [
            'items' => array_map(static fn (PermissionKey $permission): array => [
                'permission' => $permission->value,
                'roles' => [['id' => 'Role00000000000000000001', 'name' => 'Sample role']],
                'limitedTo' => [],
                'heldInGoodStanding' => false,
            ], $permissions),
            'nextCursor' => null,
        ]);
    }

    /**
     * Script the admin home's own calls: the person has no queues to work, the organization's
     * details, which the home reads for a person who may see the settings, are all set, and each card
     * the home reads for a person who may see it has nothing to show and nothing wrong.
     */
    protected function homeWithNoQueues(): void
    {
        $this->answer('GET', '/api/v1/queues', 200, ['items' => [], 'nextCursor' => null]);
        foreach (array_keys(ShowHome::ORGANIZATION_SETTINGS) as $key) {
            $this->answer('GET', '/api/v1/settings/'.$key, 200, ['key' => $key, 'secret' => false, 'isSet' => true, 'type' => 'text', 'keyed' => false, 'value' => 'Set', 'updatedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'default' => '']);
        }
        $this->answer('GET', '/api/v1/health', 200, ['status' => 'ok']);
        $this->answer('GET', '/api/v1/backups/status', 200, ['lastGoodBackup' => null, 'lastWholeStoredFiles' => null, 'lastRestoreTest' => null, 'stale' => true]);
        foreach (['/api/v1/plugins', '/api/v1/jobQueueItems', '/api/v1/rateLimitHits', '/api/v1/integrationKeys', '/api/v1/importRuns'] as $list) {
            $this->answer('GET', $list, 200, ['items' => [], 'nextCursor' => null]);
        }
    }

    /**
     * Script the organization, in a time zone of its own.
     *
     * @param  string  $timeZone  Its time zone.
     */
    protected function organizationIn(string $timeZone = 'America/New_York'): void
    {
        $this->answer('GET', '/api/v1/organization', 200, ['name' => 'Sample organization', 'timeZone' => $timeZone, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '']);
    }

    /**
     * Script the API's answer that the operation needs a fresh proof, the proof begun for the dialog,
     * and the proof given.
     *
     * @param  string  $method  The operation's method.
     * @param  string  $path  The operation's path.
     */
    protected function freshProofNeededFor(string $method, string $path): void
    {
        $this->refuse($method, $path, 403, 'freshProofNeeded', 'Please prove it is you again before doing this.');
        $this->answer('POST', '/api/v1/frontendProofs', 200, [
            'id' => 'Proof0000000000000000001',
            'action' => 'Change a setting.',
            'records' => [],
            'ways' => ['authenticatorCode', 'recoveryCode'],
            'passwordInUse' => false,
            'passkeyOptions' => null,
            'elsewhere' => false,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 300),
        ]);
        $this->answer('POST', '/api/v1/frontendProofs/Proof0000000000000000001/answers', 204);
    }

    /**
     * Answer the dialog that was drawn last with a code, for a page that only reads: the proof is given
     * at `/confirm`, and the answer is the way back to the page.
     *
     * @return TestResponse<Response> The answer to the dialog's answer.
     */
    protected function comeBackFromTheProofPage(): TestResponse
    {
        $waiting = session(FreshProofs::SESSION_KEY);
        $this->assertIsArray($waiting, 'A page waits for its dialog.');
        $state = array_key_last($waiting);
        $this->assertIsString($state);
        $this->assertSame('GET', $waiting[$state]['method'] ?? null, 'What waits is a page, whose dialog answers at /confirm.');

        return $this->post(FreshProofs::PAGE_ANSWER_PATH, [FreshProofs::STATE_FIELD => $state, FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '123456']);
    }

    /**
     * Answer the dialog that was drawn last with a code, at the form's own address: the proof is given
     * and the form sent again in that one request.
     *
     * @param  string  $action  The form's address.
     * @param  string  $method  The form's method.
     * @return TestResponse<Response> The answer to the dialog's answer, which sent the form.
     */
    protected function sendAgainAfterTheProof(string $action, string $method = 'POST'): TestResponse
    {
        $dialog = session(FreshProofs::DIALOG_KEY);
        $this->assertIsArray($dialog, 'A dialog was drawn.');
        $this->assertSame($action, $dialog['sendTo'], 'The dialog\'s answer goes to the form\'s own address.');

        return $this->call($method, $action, [FreshProofs::STATE_FIELD => $dialog['state'], FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '123456']);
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
    private function answerTo(SentRequest $request): PromiseInterface
    {
        $key = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
        if ($key === 'GET /api/v1/organization' && ! isset($this->answers[$key])) {
            return Http::response(['name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => ''], 200);
        }
        if (! str_starts_with($request->url(), self::API.'/') || ! isset($this->answers[$key])) {
            $this->unscripted[] = $key;

            return Http::response(['error' => ['code' => 'notFound', 'message' => 'Not scripted.', 'devMessage' => 'Not scripted.', 'fields' => new \stdClass]], 404);
        }
        $answer = count($this->answers[$key]) > 1 ? array_shift($this->answers[$key]) : $this->answers[$key][0];

        return Http::response($answer[1], $answer[0], ['Content-Type' => 'application/json']);
    }
}
