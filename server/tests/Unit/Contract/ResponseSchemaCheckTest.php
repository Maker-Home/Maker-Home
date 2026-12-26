<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ResponseSchemaCheck;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Route;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * An answer is checked against what its operation declares in the contract (API-1).
 */
final class ResponseSchemaCheckTest extends TestCase
{
    /** @var array<string, Route> */
    private array $routes = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach (SampleSketches::register($this->app) as $route) {
            $this->routes[$route->methods()[0].' '.$route->uri()] = $route;
        }
    }

    public function test_an_answer_as_declared_passes(): void
    {
        $this->assertSame([], $this->check('GET api/v1/sketches/{sketchId}', 200, $this->sketch()));
        $this->assertSame([], $this->check('GET api/v1/sketches', 200, ['items' => [$this->sketch()], 'nextCursor' => null, 'previousCursor' => null]));
        $this->assertSame([], $this->check('DELETE api/v1/sketches/{sketchId}', 204, null));
        $this->assertSame([], $this->check('DELETE api/v1/sketches/{sketchId}', 409, $this->refusal('takenByAnother')), 'null|Refusal: no body, or a declared refusal.');
        $this->assertSame([], $this->check('GET api/v1/sketches/{sketchId}', 200, [...$this->sketch(), 'source' => 'paper']), 'A field that may be left out may also be there.');
    }

    public function test_a_body_that_is_not_its_schema_is_named_field_by_field(): void
    {
        $sketch = $this->sketch();
        unset($sketch['title']);
        $sketch['views'] = 'many';
        $sketch['createdAt'] = 'yesterday';
        $sketch['dueOn'] = CarbonImmutable::now()->format('Y').'-02-30';
        $sketch['type'] = 'lost';
        $sketch['tags'][0]['extra'] = true;
        $sketch['owner'] = ['id' => 'Kq7m8sHd', 'etag' => '"r0123456789abcdef0123456789abcdef"', 'name' => 'Example Person', 'email' => 'not an address'];

        $this->assertSame([
            'body: has no title',
            'body.type: "lost" is not one of its values',
            'body.createdAt: is not a date-time',
            'body.dueOn: is not a date',
            'body.tags[0]: has extra, which its schema does not declare',
            'body.owner: matches 0 of the alternatives, where it matches one',
            'body.views: is string, where it is integer',
        ], $this->check('GET api/v1/sketches/{sketchId}', 200, $sketch));
    }

    public function test_a_status_the_operation_does_not_answer_or_a_body_where_it_has_none_is_refused(): void
    {
        $this->assertSame(['readSketch (GET /api/v1/sketches/{sketchId}) answered 201, which it does not declare'], $this->check('GET api/v1/sketches/{sketchId}', 201, $this->sketch()));
        $this->assertSame(['removeSketch (DELETE /api/v1/sketches/{sketchId}) answered 204 with a body, where it declares none'], $this->check('DELETE api/v1/sketches/{sketchId}', 204, ['up' => true]));
        $this->assertSame(['body: is not JSON'], $this->check('GET api/v1/sketches/{sketchId}', 200, null));
    }

    public function test_a_header_the_response_does_not_declare_is_named_and_the_frames_pass(): void
    {
        $check = $this->app->make(ResponseSchemaCheck::class);
        $read = $check->describe($this->routes['GET api/v1/sketches/{sketchId}']);

        $this->assertSame([], $check->headerProblemsOf($read, 200, ['cache-control', 'MH-Request-Id', 'ETag', 'Server-Timing', 'X-Content-Type-Options', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Content-Type', 'Content-Length', 'Date']), 'A declared header passes whatever its case, and so does one the frame names.');
        $this->assertSame([
            'readSketch (GET /api/v1/sketches/{sketchId}) answered 200 with the header Access-Control-Allow-Origin, which it does not declare',
            'readSketch (GET /api/v1/sketches/{sketchId}) answered 200 with the header Set-Cookie, which it does not declare',
        ], $check->headerProblemsOf($read, 200, ['Access-Control-Allow-Origin', 'Set-Cookie']), 'The origin rule\'s header is a public operation\'s alone.');
        $this->assertSame([], $check->headerProblemsOf($check->describe($this->routes['POST api/v1/sketches']), 503, ['Retry-After', 'Cache-Control']), 'A 503 declares the seconds to wait.');
    }

    public function test_a_refusal_carries_a_code_its_contract_names_under_its_status(): void
    {
        $this->assertSame([], $this->check('POST api/v1/sketches', 422, $this->refusal('unknownReference')));
        $this->assertSame([], $this->check('POST api/v1/sketches', 403, $this->refusal('roleHolder')));
        $this->assertSame([], $this->check('POST api/v1/sketches', 500, $this->refusal('unexpected')), 'The layer may fail any operation.');
        $this->assertSame(
            ['makeSketch (POST /api/v1/sketches) refused with sameRecord under 422, which its contract does not name there'],
            $this->check('POST api/v1/sketches', 422, $this->refusal('sameRecord')),
        );
        $this->assertSame(['body: has no error', 'body: has code, which its schema does not declare'], $this->check('POST api/v1/sketches', 422, ['code' => 'unknownReference']));
    }

    public function test_the_layers_refusals_pass_where_the_operation_can_give_them_and_nowhere_else(): void
    {
        $this->assertSame([], $this->check('POST api/v1/sketchNotices', 401, $this->refusal('noCredential')), 'Declared by the route.');
        $this->assertSame([], $this->check('GET api/v1/sketches', 401, $this->refusal('noCredential')));
        $this->assertSame([], $this->check('GET api/v1/sketchTypes/{sketchType}', 401, $this->refusal('noCredential')), 'A key sent to a public operation that is unknown or ended.');
        $this->assertSame([], $this->check('GET api/v1/sketchTypes/{sketchType}', 403, $this->refusal('addressBlocked')), 'The layer may refuse any operation so.');
        $this->assertSame([], $this->check('GET api/v1/sketches', 413, $this->refusal('requestTooLarge')));
        $this->assertSame(
            ['readSketchType (GET /api/v1/sketchTypes/{sketchType}) refused with addressBlocked under 404, which its contract does not name there'],
            $this->check('GET api/v1/sketchTypes/{sketchType}', 404, $this->refusal('addressBlocked')),
        );
        $this->assertSame(
            ['removeSketch (DELETE /api/v1/sketches/{sketchId}) refused with invalidArgument under 422, which its contract does not name there'],
            $this->check('DELETE api/v1/sketches/{sketchId}', 422, $this->refusal('invalidArgument')),
        );
        $this->assertSame(
            ['listSketches (GET /api/v1/sketches) refused with reauthenticationNeeded under 403, which its contract does not name there'],
            $this->check('GET api/v1/sketches', 403, $this->refusal('reauthenticationNeeded')),
            'It asks for no reauthentication.',
        );
        $this->assertSame(
            ['listSketches (GET /api/v1/sketches) refused with notFound under 404, which its contract does not name there'],
            $this->check('GET api/v1/sketches', 404, $this->refusal('notFound')),
            'Its path names no record.',
        );
        $this->assertSame([], $this->check('POST api/v1/sketches', 409, $this->refusal('idempotencyKeyReused')), 'It takes an idempotency key.');
        $this->assertSame(
            ['removeSketch (DELETE /api/v1/sketches/{sketchId}) refused with idempotencyKeyReused under 409, which its contract does not name there'],
            $this->check('DELETE api/v1/sketches/{sketchId}', 409, $this->refusal('idempotencyKeyReused')),
            'It takes no idempotency key.',
        );
    }

    /**
     * Check one answer.
     *
     * @param  string  $route  The route, as `METHOD uri`.
     * @param  int  $status  The status.
     * @param  ?array<string, mixed>  $body  The body; null for none.
     * @return list<string>
     */
    private function check(string $route, int $status, ?array $body): array
    {
        return $this->app->make(ResponseSchemaCheck::class)->problems($this->routes[$route], $status, $body === null ? '' : (string) json_encode((object) $body));
    }

    /**
     * A sketch as the answer writer writes one.
     *
     * @return array<string, mixed>
     */
    private function sketch(): array
    {
        return [
            'id' => 'Kq7m8sHd', 'etag' => '"r0123456789abcdef0123456789abcdef"', 'title' => 'Title', 'note' => null, 'type' => 'draft', 'createdAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'dueOn' => CarbonImmutable::now()->toDateString(), 'tags' => [['etag' => '"r0123456789abcdef0123456789abcdef"', 'label' => 'one', 'weight' => 1]], 'labels' => ['a'], 'owner' => null, 'views' => 0,
            'ratio' => 1.0, 'shared' => false, 'parentId' => null, 'counts' => ['hall' => 2], 'extras' => ['any' => ['thing']], 'setting' => 0.5,
        ];
    }

    /**
     * A refusal envelope.
     *
     * @param  string  $code  Its code.
     * @return array<string, mixed>
     */
    private function refusal(string $code): array
    {
        return ['error' => ['code' => $code, 'message' => 'No.', 'devMessage' => 'Refused.', 'fields' => new \stdClass]];
    }
}
