<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ComposedExamples;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\SchemaValidator;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * The samples the contract shows are bodies its schemas take, and hold placeholder values only (API-9, API-1);
 * and in each area whose examples are written, every JSON body an operation takes and every record its
 * answer reaches carries one.
 */
#[Group('rules')]
final class ContractExamplesTest extends TestCase
{
    /** The areas, by their tags' `x-area`, whose examples are written. */
    private const array AREAS = ['members', 'money', 'events', 'system', 'messages', 'access', 'reports', 'certifications'];

    public function test_every_example_is_a_body_its_schema_takes_and_holds_placeholders_only(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame)));
        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = $contract['components']['schemas'];
        $validator = $this->app->make(SchemaValidator::class);
        $problems = [];
        foreach ($schemas as $name => $schema) {
            foreach (is_array($schema['examples'] ?? null) ? $schema['examples'] : [] as $example) {
                $json = json_encode($example, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                /** @var \stdClass|array<mixed>|scalar|null $sent */
                $sent = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
                foreach ($validator->problems($sent, ['$ref' => '#/components/schemas/'.$name], $schemas) as $problem) {
                    $problems[] = "{$name}: {$problem}";
                }
                preg_match_all('#(?:https?://|@)([A-Za-z0-9.-]+)#', $json, $hosts);
                foreach ($hosts[1] as $host) {
                    if (preg_match('/(^|\.)example\.org$/', $host) !== 1) {
                        $problems[] = "{$name}: names the host {$host}, which is no placeholder";
                    }
                }
            }
        }

        $this->assertSame([], $problems, 'Each example is a body its schema takes, at hosts under example.org.');
    }

    public function test_every_body_taken_and_every_record_answered_in_an_area_written_carries_an_example(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame)));

        $this->assertSame([], self::withoutExample($contract, self::AREAS));
    }

    public function test_the_check_names_a_body_and_a_record_with_no_example_and_lets_a_page_and_another_area_through(): void
    {
        $object = static fn (array $properties, ?array $example = null): array => ['type' => 'object', 'properties' => $properties] + ($example === null ? [] : ['examples' => [$example]]);
        $ref = static fn (string $name): array => ['$ref' => '#/components/schemas/'.$name];
        $answer = static fn (string $name): array => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $ref($name)]]]];
        $contract = [
            'tags' => [['name' => 'tools', 'x-area' => 'access'], ['name' => 'people', 'x-area' => 'members']],
            'paths' => [
                '/tools' => ['post' => ['tags' => ['tools'], 'operationId' => 'createTool', 'requestBody' => ['content' => ['application/json' => ['schema' => $ref('createToolRequest')]]], 'responses' => $answer('tool')]],
                '/people' => [
                    'get' => ['tags' => ['people'], 'operationId' => 'listPeople', 'responses' => $answer('personList')],
                    'post' => ['tags' => ['people'], 'operationId' => 'createPerson', 'requestBody' => ['content' => ['application/json' => ['schema' => $ref('createPersonRequest')]]], 'responses' => $answer('person')],
                ],
            ],
            'components' => ['schemas' => [
                'createToolRequest' => $object(['name' => ['type' => 'string']]),
                'tool' => $object(['name' => ['type' => 'string']]),
                'createPersonRequest' => $object(['name' => ['type' => 'string']]),
                'person' => $object(['name' => ['type' => 'string'], 'household' => $ref('household')], ['name' => 'Sample Person']),
                'household' => $object(['name' => ['type' => 'string']]),
                'personList' => $object(['items' => ['type' => 'array', 'items' => $ref('person')]], ['items' => []]),
            ]],
        ];

        $this->assertSame(['createPersonRequest, taken by createPerson, has no example', 'household, answered by listPeople, has no example'], self::withoutExample($contract, ['members']));
    }

    /**
     * Each JSON body an operation of the areas takes, and each record its answer of success reaches, that
     * carries no example: a line for each schema, naming an operation that reaches it.
     *
     * @param  array<array-key, mixed>  $contract  The decoded contract.
     * @param  list<string>  $areas  The areas, by their tags' `x-area`.
     * @return list<string>
     */
    public static function withoutExample(array $contract, array $areas): array
    {
        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = $contract['components']['schemas'] ?? [];
        $areaOf = [];
        foreach ($contract['tags'] ?? [] as $tag) {
            $areaOf[$tag['name']] = $tag['x-area'] ?? null;
        }
        /** @var array<string, string> $lines */
        $lines = [];
        foreach ($contract['paths'] ?? [] as $item) {
            foreach (is_array($item) ? $item : [] as $operation) {
                if (! is_array($operation) || ! isset($operation['operationId']) || array_intersect(array_map(static fn (string $tag): mixed => $areaOf[$tag] ?? null, $operation['tags'] ?? []), $areas) === []) {
                    continue;
                }
                $id = $operation['operationId'];
                $body = $operation['requestBody']['content']['application/json']['schema'] ?? null;
                if (is_array($body)) {
                    $name = self::named($body);
                    $examples = $name === null ? ($body['examples'] ?? null) : ($schemas[$name]['examples'] ?? null);
                    if ($examples === null) {
                        $lines[$name ?? $id] = ($name ?? "the body of {$id}").", taken by {$id}, has no example";
                    }
                }
                $reached = [];
                foreach ($operation['responses'] ?? [] as $status => $response) {
                    if (str_starts_with((string) $status, '2')) {
                        foreach ($response['content'] ?? [] as $type => $content) {
                            if (str_contains((string) $type, 'json')) {
                                self::reach(is_array($content['schema'] ?? null) ? $content['schema'] : [], $schemas, $reached);
                            }
                        }
                    }
                }
                foreach (array_keys($reached) as $name) {
                    $schema = $schemas[$name] ?? [];
                    if ((($schema['type'] ?? null) === 'object' || isset($schema['properties'])) && ! isset($schema['examples'])) {
                        $lines[$name] ??= "{$name}, answered by {$id}, has no example";
                    }
                }
            }
        }
        ksort($lines, SORT_STRING);

        return array_values($lines);
    }

    /**
     * The name of the schema a reference names; null for any other schema.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     */
    private static function named(array $schema): ?string
    {
        $reference = $schema['$ref'] ?? null;

        return is_string($reference) && str_starts_with($reference, '#/components/schemas/') ? substr($reference, strlen('#/components/schemas/')) : null;
    }

    /**
     * Every named schema a schema reaches, by name.
     *
     * @param  array<array-key, mixed>  $schema  The schema, or a part of it.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     * @param  array<string, true>  $reached  The names reached so far.
     */
    private static function reach(array $schema, array $schemas, array &$reached): void
    {
        $name = self::named($schema);
        if ($name !== null && ! isset($reached[$name])) {
            $reached[$name] = true;
            self::reach($schemas[$name] ?? [], $schemas, $reached);
        }
        foreach ($schema as $key => $part) {
            if ($key !== 'examples' && is_array($part)) {
                self::reach($part, $schemas, $reached);
            }
        }
    }

    public function test_a_resource_class_and_a_form_request_write_the_example_they_declare(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate(SampleSketches::register($this->app), SampleSketches::frame(), everyWebhook: false)));

        $this->assertSame([['id' => 'Kq7m8sHd', 'etag' => ComposedExamples::TAG, 'name' => 'Example Person']], $contract['components']['schemas']['sketchOwner']['examples'] ?? null);
        $this->assertSame([['title' => 'A sketch', 'type' => 'draft', 'shared' => true]], $contract['components']['schemas']['makeSketchRequest']['examples'] ?? null);
    }
}
