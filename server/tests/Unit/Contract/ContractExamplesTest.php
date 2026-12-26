<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ComposedExamples;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\SchemaValidator;
use App\Services\Contract\UndocumentedSchemas;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * The samples the contract shows are bodies its schemas take, and hold placeholder values only (API-9, API-1);
 * and the generator stops at a JSON body an operation takes, or a record its answer reaches, that carries none.
 */
#[Group('rules')]
final class ContractExamplesTest extends TestCase
{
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

    public function test_the_stop_names_a_body_and_a_record_with_no_example_and_lets_a_page_and_a_form_through(): void
    {
        $object = static fn (array $properties, ?array $example = null): array => ['type' => 'object', 'properties' => $properties] + ($example === null ? [] : ['examples' => [$example]]);
        $ref = static fn (string $name): array => ['$ref' => '#/components/schemas/'.$name];
        $answer = static fn (string $name): array => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => $ref($name)]]]];
        $operations = [
            ['operationId' => 'listPeople', 'responses' => $answer('personList')],
            ['operationId' => 'createPerson', 'requestBody' => ['content' => ['application/json' => ['schema' => $ref('createPersonRequest')]]], 'responses' => $answer('person')],
            ['operationId' => 'unsubscribe', 'requestBody' => ['content' => ['application/x-www-form-urlencoded' => ['schema' => $ref('unsubscribeRequest')]]], 'responses' => ['204' => ['description' => 'Done']]],
        ];
        $schemas = [
            'createPersonRequest' => $object(['name' => ['type' => 'string']]),
            'unsubscribeRequest' => $object(['secret' => ['type' => 'string']]),
            'person' => $object(['name' => ['type' => 'string'], 'household' => $ref('household')], ['name' => 'Sample Person']),
            'household' => $object(['name' => ['type' => 'string']]),
            'personList' => $object(['items' => ['type' => 'array', 'items' => $ref('person')]], ['items' => []]),
        ];

        $this->assertSame(['createPersonRequest, taken by createPerson, has no example', 'household, answered by listPeople, has no example'], UndocumentedSchemas::withoutExample($operations, $schemas));
    }

    public function test_a_resource_class_and_a_form_request_write_the_example_they_declare(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate(SampleSketches::register($this->app), SampleSketches::frame(), everyWebhook: false)));

        $this->assertSame([['id' => 'Kq7m8sHd', 'etag' => ComposedExamples::TAG, 'name' => 'Example Person']], $contract['components']['schemas']['sketchOwner']['examples'] ?? null);
        $this->assertSame([['title' => 'A sketch', 'type' => 'draft', 'shared' => true]], $contract['components']['schemas']['makeSketchRequest']['examples'] ?? null);
    }
}
