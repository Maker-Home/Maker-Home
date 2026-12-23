<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Http\Middleware\ResolveInputIds;
use App\Services\Contract\ContractFiles;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\FileBodyRequest;
use App\Support\Api\InputIdNames;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Contract\OpaqueBodyRequest;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\BodyIdFields;
use Tests\TestCase;

/**
 * Every id an operation takes is resolved by the one step, through the table of names ({@see InputIdNames}),
 * or declared by its request in another form (API-1, PRM-15).
 */
#[Group('rules')]
final class RecordIdsTest extends TestCase
{
    public function test_every_listed_name_has_a_resolver(): void
    {
        $records = $this->app->make(PathRecords::class);
        $missing = array_keys(array_filter(InputIdNames::all(), static fn (string $parameter): bool => ! $records->has($parameter)));

        $this->assertSame([], $missing, 'Each listed name whose path parameter has no resolver.');
    }

    public function test_every_id_a_write_takes_is_listed_or_declared_and_resolved_by_the_step(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $components = (array) ($contract['components']['schemas'] ?? []);
        $requests = $this->requestsByOperation();
        $resolvers = $this->app->make(PathRecords::class);
        $unknown = [];
        $walked = 0;
        foreach ((array) $contract['paths'] as $path => $operations) {
            foreach ((array) $operations as $method => $operation) {
                if (! is_array($operation) || ! in_array($method, ['post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }
                $operationId = (string) ($operation['operationId'] ?? '');
                $form = $requests[$operationId] ?? null;
                $declared = $form === null ? [] : ResolveInputIds::declared($form);
                $fields = [...BodyIdFields::ofBody($operation, $components), ...array_combine(BodyIdFields::ofQuery($operation), BodyIdFields::ofQuery($operation))];
                foreach ($fields as $field => $key) {
                    $walked++;
                    if (ResolveInputIds::isDeclared($declared, $field)) {
                        continue;
                    }
                    $parameter = InputIdNames::parameterOf($key);
                    if ($parameter === null) {
                        $unknown[] = $operationId.' '.$field.': neither listed nor declared';

                        continue;
                    }
                    if ($form === null || is_subclass_of($form, FileBodyRequest::class) || is_subclass_of($form, OpaqueBodyRequest::class)) {
                        $unknown[] = $operationId.' '.$field.': its body is one the step does not walk';

                        continue;
                    }
                    // A record that is part of another is found only beside that record in the path; anywhere else the step could not find it.
                    $parent = $resolvers->has($parameter) ? $resolvers->resolverFor($parameter)->parentParameter() : null;
                    if ($parent !== null && ! str_contains((string) $path, '{'.$parent.'}')) {
                        $unknown[] = $operationId.' '.$field.': part of a '.$parent.' its path does not name';
                    }
                }
            }
        }

        $this->assertGreaterThan(100, $walked, 'The ids of the bodies were found.');
        $this->assertSame([], array_values(array_unique($unknown)), 'Each id a write takes that the step would pass over: operation field: why.');
    }

    public function test_no_operation_judges_an_id_of_its_body_by_hand_through_the_judge_of_records(): void
    {
        $this->assertFalse((new \ReflectionClass(RecordPermissions::class))->hasMethod('fromBody'));
    }

    /**
     * Each operation's request class, by the operation's id.
     *
     * @return array<string, class-string>
     */
    private function requestsByOperation(): array
    {
        $requests = [];
        $operations = $this->app->make(OperationDeclarations::class);
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $name = $operations->operationId($route);
            $form = ResolveInputIds::formRequestOf($route);
            if (is_string($name) && $form !== null) {
                $requests[$name] = $form;
            }
        }

        return $requests;
    }
}
