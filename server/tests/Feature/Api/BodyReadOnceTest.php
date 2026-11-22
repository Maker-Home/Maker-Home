<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Services\Audit\WorkingStore;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\Operations\SampleTextRequest;
use Tests\Support\Api\Operations\TakeSampleText;
use Tests\Support\Api\SampleOperations;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedPermissionAnswer;
use Tests\Support\StaticSettings;

/**
 * The API layer reads a JSON body once (docs/design.md SEC-17, SEC-48, API-4): the input check and every
 * later step take the fields Laravel decoded for the request, and the idempotency fingerprint hashes the
 * body where the request keeps it. A body goes through every step of the layer, an idempotency key with
 * it, to an operation that only reads its fields.
 *
 * What the call holds at its peak, above what the process held before it, is bound to a little more than
 * the one decoded copy, so a step that decodes or copies the body again fails here. The body is made
 * before the call, as a server reads it before the layer runs, so the bound counts the layer's own copies
 * alone. That test takes more than two seconds and is in the group `slow`.
 */
final class BodyReadOnceTest extends ApiTestCase
{
    /** The path of the operation. */
    private const string PATH = '/api/v1/sampleTexts';

    /** What the peak may be above the body's length, as a share of it: a second copy would double it. */
    private const float SHARE_ABOVE = 0.25;

    /** What the peak may be above the body's length besides, in bytes: the layer's own work for any call. */
    private const int BYTES_ABOVE = 512 * 1024;

    /** @var array<string, string> */
    private array $server;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings($values));
        $ids = $this->app->make(PublicIdGenerator::class);
        $memberId = $ids->next();
        $callers = new ScriptedCallerIdentifier;
        $callers->accept('member', new Caller(CredentialType::Token, $memberId, $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $permissions = new ScriptedPermissionAnswer;
        $permissions->hold($memberId, Permission::MembersPersonUpdate);
        $this->app->instance(PermissionAnswer::class, $permissions);
        $this->server = $this->transformHeadersToServerVars(['Authorization' => 'Bearer member']);
        $this->server['CONTENT_TYPE'] = 'application/json';

        SampleOperations::register($this->app);
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Route::post('/sampleTexts', TakeSampleText::class)->middleware([
                CheckPermission::using(Permission::MembersPersonUpdate),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
                KeepIdempotency::class,
            ]);
        });
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->app->forgetInstance(SampleTextRequest::class);
        parent::tearDown();
    }

    #[Group('slow')]
    public function test_the_layer_holds_a_large_body_once(): void
    {
        $this->send($this->body(1000), self::key())->assertStatus(200);

        foreach ([[1_000_000, ''], [5_000_000, ''], [13_300_000, ''], [5_000_000, "\n"]] as [$length, $after]) {
            $body = $this->body($length).$after;
            $text = $this->textOf($body);
            $key = self::key();
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $answer = $this->send($body, $key);
            $peak = memory_get_peak_usage() - $before;

            $answer->assertStatus(200)->assertJsonPath('length', strlen($text))->assertJsonPath('sha256', hash('sha256', $text));
            $bound = (int) (strlen($body) * (1 + self::SHARE_ABOVE)) + self::BYTES_ABOVE;
            $this->assertLessThanOrEqual($bound, $peak, sprintf('A body of %d bytes took %d bytes at the peak of its call, over the bound of %d: a step of the layer holds a second copy of it.', strlen($body), $peak, $bound));
        }
    }

    public function test_the_fingerprint_is_the_digest_of_the_request_as_sent(): void
    {
        $key = self::key();
        $body = '{"text":"Sample text","note":"Sample note"}';

        $first = $this->send($body, $key)->assertStatus(200);
        $repeat = $this->send($body, $key)->assertStatus(200);

        $this->assertSame($first->getContent(), $repeat->getContent());
        $kept = $this->app->make(WorkingStore::class)->table(WorkingTable::IdempotencyKeys)->where('key', $key)->pluck('request_fingerprint')->all();
        $this->assertSame([hash('sha256', "POST\n".self::PATH."\n\n".$body)], $kept, 'One answer is kept, under the digest of the method, the path, the query and the body, one to a line.');
        foreach (['{ "text": "Sample text", "note": "Sample note" }', '{"note":"Sample note","text":"Sample text"}', $body."\n"] as $same) {
            $this->send($same, $key)->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        }
    }

    public function test_a_body_is_taken_only_where_it_is_a_json_object_or_array(): void
    {
        $notJson = 'A body is a JSON object, sent as application/json.';
        $object = '{"text":"Sample text"}';
        $deep = str_repeat('[', 513).str_repeat(']', 513);
        foreach (['{"text":', '"Sample text"', '7', '{"text":"Sample text"}x', 'null', "\xEF\xBB\xBF".$object, $deep] as $body) {
            $this->send($body, self::key())->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.devMessage', $notJson);
        }

        $this->send('{}', self::key())->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['text']]]);
        $this->send(" {\"text\":\"Sample text\"}\r\n", self::key())->assertStatus(200)->assertJsonPath('length', 11);
        // Whitespace alone is no body; a NUL or a vertical tab at the edge passes the check, trimmed, and the operation reads no field in it.
        foreach ([" \t\r\n ", "\0".$object, $object."\0", "\v".$object, $object."\v"] as $body) {
            $this->send($body, self::key())->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['text']]]);
        }
        $this->call('POST', self::PATH, [], [], [], [...$this->server, 'CONTENT_TYPE' => 'application/json; charset=utf-8', 'HTTP_IDEMPOTENCY_KEY' => self::key()], $object)
            ->assertStatus(200)->assertJsonPath('length', 11);
        $this->call('GET', '/api/v1/sampleStatus', [], [], [], $this->server, '{"first":1,"second":2}')
            ->assertStatus(400)->assertJsonPath('error.fields.first', 'The operation takes no such field.')->assertJsonPath('error.fields.second', 'The operation takes no such field.');
    }

    /**
     * Send a body to the operation as it is, under an idempotency key.
     *
     * @param  string  $body  The JSON body.
     * @param  string  $key  The idempotency key.
     * @return TestResponse<Response>
     */
    private function send(string $body, string $key): TestResponse
    {
        return $this->call('POST', self::PATH, [], [], [], [...$this->server, 'HTTP_IDEMPOTENCY_KEY' => $key], $body);
    }

    /**
     * A new idempotency key.
     */
    private static function key(): string
    {
        return 'body-read-once-'.bin2hex(random_bytes(8));
    }

    /**
     * A JSON body of about a length: one field holding base64 text, encoded as a client encodes it, with
     * each slash escaped.
     *
     * @param  int  $length  About how long the body is, in bytes.
     */
    private function body(int $length): string
    {
        return json_encode(['text' => base64_encode(random_bytes(max(1, intdiv($length * 3, 4) - 12)))], JSON_THROW_ON_ERROR);
    }

    /**
     * The text a body holds.
     *
     * @param  string  $body  The JSON body.
     */
    private function textOf(string $body): string
    {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) && is_string($decoded['text'] ?? null) ? $decoded['text'] : '';
    }
}
