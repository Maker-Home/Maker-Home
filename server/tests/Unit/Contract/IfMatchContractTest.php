<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Contracts\NamedReadPathRecordResource;
use App\Contracts\PathRecordResource;
use App\Enums\Contract\NoIfMatch;
use App\Http\Middleware\RequireIfMatch;
use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\TagReads;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use App\Support\Api\RecordTag;
use App\Support\Api\ResolvedPath;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Route;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\People\ReadSketch;
use Tests\Unit\Contract\Samples\People\RemoveSketch;
use Tests\Unit\Contract\Samples\SampleSketches;
use Tests\Unit\Contract\Samples\SketchResource;

/**
 * A write's declaration of the record's version tag, `x-ifMatch`, as the contract and the client carry it, and the
 * tag an answer sends as `ETag` (API-26, API-1).
 */
final class IfMatchContractTest extends TestCase
{
    public function test_a_write_that_takes_the_tag_requires_if_match_and_answers_412_and_428_and_one_that_takes_none_says_why(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $guarded = $contract['paths']['/api/v1/documents/{documentId}']['patch'];
        $outside = $contract['paths']['/api/v1/documents']['post'];

        $this->assertSame(['of' => 'documentId', TagReads::READ => 'readDocument'], $guarded['x-ifMatch']);
        $header = array_values(array_filter($guarded['parameters'], static fn (array $parameter): bool => ($parameter['name'] ?? null) === 'If-Match'));
        $this->assertCount(1, $header);
        $this->assertSame('header', $header[0]['in']);
        $this->assertTrue($header[0]['required']);
        $this->assertSame("The record's `etag` as it was read, asked of a caller who is given the record: the call is refused without it, and where the record has changed since.", $header[0]['description']);
        $this->assertSame(['changedSinceRead'], $guarded['responses']['412']['x-refusalCodes']);
        $this->assertSame(['ifMatchNeeded'], $guarded['responses']['428']['x-refusalCodes']);
        $this->assertSame(['none' => 'makesRecord'], $outside['x-ifMatch']);
        $this->assertSame([], array_values(array_filter($outside['parameters'], static fn (array $parameter): bool => ($parameter['name'] ?? null) === 'If-Match')));
        $this->assertArrayNotHasKey('412', $outside['responses']);
        $this->assertArrayNotHasKey('428', $outside['responses']);
    }

    public function test_the_client_gives_each_write_that_takes_the_tag_an_if_match_argument_and_no_other_method(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $guarded = [];
        foreach ($contract['paths'] as $item) {
            foreach ($item as $operation) {
                if (is_array($operation) && isset($operation['x-ifMatch']['of'])) {
                    $guarded[] = (string) $operation['operationId'];
                }
            }
        }
        sort($guarded);

        $client = $this->app->make(ClientGenerator::class)->files($contract)['ApiClient.php'];

        preg_match_all('/public function (\w+)\(([^)]*)\)/', $client, $methods, PREG_SET_ORDER);
        $taking = [];
        foreach ($methods as [, $name, $arguments]) {
            if (str_contains($arguments, '$ifMatch')) {
                $taking[] = $name;
                $this->assertStringContainsString('string $ifMatch', $arguments, "{$name} takes the tag as a string it cannot leave out.");
                $this->assertStringNotContainsString('?string $ifMatch', $arguments, "{$name} takes the tag as a string it cannot leave out.");
            }
        }
        sort($taking);
        $this->assertContains('changeDocument', $guarded);
        $this->assertSame($guarded, $taking);
        $this->assertStringContainsString("\$headers['If-Match'] = \$ifMatch;", $client);
    }

    public function test_every_success_declares_etag_exactly_where_its_json_answer_requires_a_top_level_etag(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $wrong = [];
        $declared = 0;
        foreach ($contract['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                if (! is_array($operation) || ! isset($operation['responses'])) {
                    continue;
                }
                foreach ($operation['responses'] as $status => $response) {
                    if (! str_starts_with((string) $status, '2') || isset($response['$ref'])) {
                        continue;
                    }
                    $written = $response['content']['application/json']['schema'] ?? null;
                    $schema = self::resolved($contract, is_array($written) ? $written : null);
                    $tagged = in_array(RecordTag::FIELD, $schema['required'] ?? [], true) && isset($schema['properties'][RecordTag::FIELD]);
                    $sent = isset($response['headers']['ETag']);
                    $declared += $sent ? 1 : 0;
                    if ($tagged !== $sent) {
                        $wrong[] = "{$method} {$path} {$status}";
                    }
                    if ($sent) {
                        $this->assertSame(['$ref' => '#/components/headers/'.ContractFrame::ETAG], $response['headers']['ETag']);
                    }
                }
            }
        }

        $this->assertSame([], $wrong);
        $this->assertGreaterThan(0, $declared, 'The walk read answers that send the tag.');
        $this->assertSame(ContractFrame::HEADERS[ContractFrame::ETAG], $contract['components']['headers'][ContractFrame::ETAG]);
    }

    public function test_the_reasons_a_write_takes_no_tag_are_the_ones_api_26_names(): void
    {
        $this->assertSame(
            ['makesRecord', 'setMember', 'safeToRepeat', 'namesNoRecord', 'ownCredential', 'lastWriteWins', 'tagsInBody'],
            array_map(static fn (NoIfMatch $reason): string => $reason->value, NoIfMatch::cases()),
        );
    }

    public function test_every_write_that_takes_a_tag_names_a_read_that_gives_it(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());

        $this->assertSame([], self::tagReadFindings($contract));
    }

    public function test_the_walk_fails_a_tag_with_no_read_a_read_that_is_no_get_and_one_whose_answer_carries_no_tag(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        unset($contract['paths']['/api/v1/documents/{documentId}']['patch']['x-ifMatch'][TagReads::READ]);
        $contract['paths']['/api/v1/people/{personId}']['patch']['x-ifMatch'][TagReads::READ] = 'changeDocument';
        $contract['paths']['/api/v1/programs/{programId}']['patch']['x-ifMatch'][TagReads::READ] = 'readSessionReviewPicture';

        $this->assertSame([
            'changePerson: names changeDocument as the read of its tag, which is no GET of the contract',
            'changeProgram: names readSessionReviewPicture as the read of its tag, whose answer and its rows carry no etag',
            'changeDocument: takes the tag of documentId and names no read that gives it',
        ], self::tagReadFindings($contract));
    }

    public function test_the_generator_names_the_read_of_a_tag_from_the_class_its_record_is_built_as(): void
    {
        $this->app->make(PathRecords::class)->registerResource('sketchId', static fn (): PathRecordResource => new class implements PathRecordResource
        {
            /** No sketch: the class it declares is what the contract reads. */
            #[\Override]
            public function lockAndGet(ResolvedPath $path, Caller $caller): ?SketchResource
            {
                return null;
            }
        });

        $this->assertSame(['of' => 'sketchId', TagReads::READ => 'readSketch'], $this->sketchRemoval()['x-ifMatch'], 'The read answers the class, and the list whose row it is comes after it.');
    }

    public function test_the_generator_names_the_read_a_records_answer_names(): void
    {
        $this->app->make(PathRecords::class)->registerResource('sketchId', static fn (): PathRecordResource => new class implements NamedReadPathRecordResource
        {
            /** The sketch's read. */
            #[\Override]
            public function read(): string
            {
                return ReadSketch::class;
            }

            /** No sketch, and no class declared. */
            #[\Override]
            public function lockAndGet(ResolvedPath $path, Caller $caller): ?object
            {
                return null;
            }
        });

        $this->assertSame(['of' => 'sketchId', TagReads::READ => 'readSketch'], $this->sketchRemoval()['x-ifMatch']);
    }

    public function test_the_generator_stops_at_a_tag_whose_record_declares_no_class_and_names_no_read(): void
    {
        $this->app->make(PathRecords::class)->registerResource('sketchId', static fn (): PathRecordResource => new class implements PathRecordResource
        {
            /** No sketch, and no class declared. */
            #[\Override]
            public function lockAndGet(ResolvedPath $path, Caller $caller): ?object
            {
                return null;
            }
        });

        $this->expectException(ContractError::class);
        $this->expectExceptionMessage('removeSketch: takes the tag of sketchId, and its answer declares no class it builds and names no read; it implements '.NamedReadPathRecordResource::class);
        $this->sketchRemoval();
    }

    /**
     * The samples' removal of a sketch, as the contract writes it once it takes the sketch's tag.
     *
     * @return array<string, mixed>
     */
    private function sketchRemoval(): array
    {
        $routes = SampleSketches::register($this->app);
        foreach ($routes as $route) {
            if ($route->getControllerClass() === RemoveSketch::class) {
                self::takeTagOf($route, 'sketchId');
            }
        }
        $contract = $this->app->make(ContractGenerator::class)->generate($routes, SampleSketches::frame(), everyWebhook: false);

        return $contract['paths']['/api/v1/sketches/{sketchId}']['delete'];
    }

    /**
     * Have a route take the tag of a record, beside what it declares.
     *
     * @param  Route  $route  The route.
     * @param  string  $name  The name the tag is of.
     */
    private static function takeTagOf(Route $route, string $name): void
    {
        $middleware = $route->getAction('middleware');
        $route->setAction([...$route->getAction(), 'middleware' => [...(is_array($middleware) ? $middleware : []), RequireIfMatch::of($name)]]);
        $route->computedMiddleware = null;
    }

    /**
     * What is wrong with the reads a contract's writes name for their tags (API-26): a write that takes a tag and
     * names no read, a read that is no GET of the contract, and a GET whose answer, and each row of it, carry no
     * `etag`.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function tagReadFindings(array $contract): array
    {
        $gets = [];
        foreach ($contract['paths'] as $item) {
            if (isset($item['get']['operationId'])) {
                $gets[(string) $item['get']['operationId']] = $item['get'];
            }
        }
        $findings = [];
        foreach ($contract['paths'] as $item) {
            foreach ($item as $operation) {
                $of = is_array($operation) ? ($operation['x-ifMatch'][RequireIfMatch::OF] ?? null) : null;
                if (! is_string($of)) {
                    continue;
                }
                $id = (string) $operation['operationId'];
                $read = $operation['x-ifMatch'][TagReads::READ] ?? null;
                if (! is_string($read)) {
                    $findings[] = "{$id}: takes the tag of {$of} and names no read that gives it";
                } elseif (! isset($gets[$read])) {
                    $findings[] = "{$id}: names {$read} as the read of its tag, which is no GET of the contract";
                } elseif (! self::carriesTag($contract, $gets[$read])) {
                    $findings[] = "{$id}: names {$read} as the read of its tag, whose answer and its rows carry no etag";
                }
            }
        }

        return $findings;
    }

    /**
     * Whether a GET's answer, or each row of the page it answers, carries `etag`.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<string, mixed>  $get  The GET as written.
     */
    private static function carriesTag(array $contract, array $get): bool
    {
        $answer = self::resolved($contract, $get['responses']['200']['content']['application/json']['schema'] ?? null);
        $row = self::resolved($contract, $answer['properties']['items']['items'] ?? null);
        foreach ([$answer, $row] as $schema) {
            if (in_array(RecordTag::FIELD, $schema['required'] ?? [], true) && isset($schema['properties'][RecordTag::FIELD])) {
                return true;
            }
        }

        return false;
    }

    /**
     * A schema with its reference followed to the named schema; an empty one for none.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  ?array<string, mixed>  $schema  The schema as written; null for none.
     * @return array<string, mixed>
     */
    private static function resolved(array $contract, ?array $schema): array
    {
        while (is_array($schema) && isset($schema['$ref']) && is_string($schema['$ref'])) {
            $schema = $contract['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))] ?? null;
        }

        return is_array($schema) ? $schema : [];
    }
}
