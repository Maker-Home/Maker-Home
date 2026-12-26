<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\People\ListPeopleRequest;
use App\Http\Resources\Lists\ListNeighbors;
use App\Services\Contract\ListFilterSchemas;
use App\Support\Contract\DayRange;
use App\Support\Contract\SchemaRegistry;
use App\Support\Lists\DatePreset;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\Filters\FilteredSketch;
use Tests\Unit\Contract\Samples\Filters\FilteredSketchesRequest;
use Tests\Unit\Contract\Samples\Filters\MisfiledSketchesRequest;
use Tests\Unit\Contract\Samples\Filters\MisnamedRangesSketchesRequest;
use Tests\Unit\Contract\Samples\Filters\MisrangedSketchesRequest;
use Tests\Unit\Contract\Samples\Filters\SketchOwnersRequest;
use Tests\Unit\Contract\Samples\Filters\TwiceRangedSketchesRequest;
use Tests\Unit\Contract\Samples\SketchOwner;

/**
 * The contract says, on each filter and order of a list, the permission that shows the field it reads (API-5,
 * SEC-10).
 */
final class ListFilterSchemasTest extends TestCase
{
    public function test_a_filter_names_the_permission_that_shows_its_field_and_one_every_caller_of_the_list_sees_names_none(): void
    {
        [$described, $problems] = $this->written([self::sketches(), self::neighbors()], [
            'listSketches' => FilteredSketchesRequest::class,
            'readSketchNeighbors' => FilteredSketchesRequest::class,
        ]);

        $this->assertSame([], $problems);
        $expected = [
            'search' => null,
            'priceFrom' => ['money.account.view'],
            'noted' => ['members.person.view', 'system.role.view'],
            'listNoted' => null,
            'paid' => ['money.paymentMethod.view'],
            'shared' => null,
            'sort' => ['price' => ['money.account.view'], '-price' => ['money.account.view']],
        ];
        $this->assertSame($expected, self::shownWith($described[0]['operation']));
        $this->assertSame($expected, self::shownWith($described[1]['operation']), 'A neighbors read names what its list names.');
    }

    public function test_a_filter_on_a_field_of_a_persons_record_names_the_permission_its_visibility_class_is_seen_with(): void
    {
        $owners = self::list('listSketchOwners', '/api/v1/sketchOwners', 'sketchOwnerList', ['email']);

        [$described, $problems] = $this->written([$owners], ['listSketchOwners' => SketchOwnersRequest::class]);

        $this->assertSame([], $problems);
        $this->assertSame(['email' => [VisibilityClass::Profile->getVisibilityPermission()->value]], self::shownWith($described[0]['operation']));
    }

    public function test_the_generator_stops_at_a_filter_declared_wrong_and_at_filters_where_no_list_is(): void
    {
        $misfiled = self::list('listMisfiledSketches', '/api/v1/misfiledSketches', 'filteredSketchList', ['search', 'width', 'priceFrom']);
        $read = ['method' => 'get', 'path' => '/api/v1/sketches/{sketchId}', 'tag' => 'sketches', 'operationId' => 'readSketch', 'pathParameters' => [],
            'operation' => ['x-permission' => 'members.personList.view', 'parameters' => [], 'responses' => ['200' => ['content' => ['application/json' => ['schema' => SchemaRegistry::refTo('filteredSketch')]]]]]];
        $stray = self::neighbors();
        $stray['path'] = '/api/v1/strays/{strayId}/neighbors';
        $stray['operationId'] = 'readStrayNeighbors';

        [, $problems] = $this->written([$misfiled, $read, $stray], [
            'listMisfiledSketches' => MisfiledSketchesRequest::class,
            'readSketch' => FilteredSketchesRequest::class,
            'readStrayNeighbors' => FilteredSketchesRequest::class,
        ]);

        $this->assertSame([
            'listMisfiledSketches: the filter colour is not a filter its request takes',
            'listMisfiledSketches: the filter search is declared twice',
            'listMisfiledSketches: the filter priceFrom both reads a field and says a permission of its own',
            'listMisfiledSketches: width is not a field of '.FilteredSketch::class,
            'readSketch: its request declares filters, and it answers no list',
            'readStrayNeighbors: it answers a record\'s neighbors, and no list stands at /api/v1/strays beside it',
        ], $problems);
    }

    public function test_the_generator_stops_at_a_range_of_days_declared_wrong_and_at_two_ranges(): void
    {
        $misranged = self::list('listMisrangedSketches', '/api/v1/misrangedSketches', 'filteredSketchList', ['priceFrom', 'pricePreset']);
        $twice = self::list('listTwiceRangedSketches', '/api/v1/twiceRangedSketches', 'filteredSketchList', ['priceFrom', 'priceBefore', 'pricePreset']);

        [, $problems] = $this->written([$misranged, $twice], [
            'listMisrangedSketches' => MisrangedSketchesRequest::class,
            'listTwiceRangedSketches' => TwiceRangedSketchesRequest::class,
        ]);

        $this->assertSame([
            'listMisrangedSketches: its range of days names priceBefore, which is not a field its request takes',
            'listMisrangedSketches: the preset pricePreset has no filter that reads what its bounds read',
            'listTwiceRangedSketches: its request declares more than one range of days',
        ], $problems);
    }

    public function test_the_generator_stops_at_a_bound_of_a_range_named_otherwise_than_the_moment_or_day_it_reads(): void
    {
        $misnamed = self::list('listMisnamedSketches', '/api/v1/misnamedSketches', 'filteredSketchList', ['drawnAtFrom', 'drawnBefore', 'from', 'to', 'soldFrom', 'until']);
        $formats = ['drawnAtFrom' => 'date-time', 'drawnBefore' => 'date-time', 'from' => 'date-time', 'to' => 'date-time', 'soldFrom' => 'date', 'until' => 'date'];
        foreach ($misnamed['operation']['parameters'] as $index => $parameter) {
            if (isset($parameter['name'], $formats[$parameter['name']])) {
                $misnamed['operation']['parameters'][$index]['schema']['format'] = $formats[$parameter['name']];
            }
        }

        [, $problems] = $this->written([$misnamed], ['listMisnamedSketches' => MisnamedRangesSketchesRequest::class]);

        $this->assertSame([
            'listMisnamedSketches: the filter drawnAtFrom bounds a range of moments of drawnAt, and is not named drawnFrom or drawnBefore',
            'listMisnamedSketches: the filter to bounds a range of moments of at, and is not named from or before',
            'listMisnamedSketches: the filter soldFrom bounds a range of days, and is not named from or until',
        ], $problems);
    }

    public function test_each_lists_preset_of_days_takes_the_presets_and_names_what_its_bounds_name(): void
    {
        $contract = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, 512, JSON_THROW_ON_ERROR);
        $presets = [];
        foreach ($contract['paths'] as $operations) {
            foreach ($operations as $operation) {
                $parameters = [];
                foreach (is_array($operation) ? $operation['parameters'] ?? [] : [] as $parameter) {
                    if (isset($parameter['name'])) {
                        $parameters[$parameter['name']] = $parameter;
                    }
                }
                foreach (['raisedPreset' => 'raisedFrom', 'checkedPreset' => 'checkedFrom', 'startedPreset' => 'startedFrom', 'datePreset' => 'from'] as $preset => $bound) {
                    if (isset($parameters[$preset])) {
                        $presets[$operation['operationId']] = $preset;
                        $this->assertSame(['$ref' => '#/components/schemas/datePreset'], $parameters[$preset]['schema'], $operation['operationId']);
                        $this->assertSame(DayRange::DESCRIPTION, $parameters[$preset]['description'], $operation['operationId']);
                        $this->assertSame($parameters[$bound]['x-shownWith'] ?? null, $parameters[$preset]['x-shownWith'] ?? null, $operation['operationId']);
                        $this->assertFalse($parameters[$preset]['required']);
                    }
                }
            }
        }
        ksort($presets);

        $this->assertSame([
            'listAccessRecords' => 'checkedPreset',
            'listAuditEntries' => 'datePreset',
            'listAuditTransactions' => 'datePreset',
            'listBillingRuns' => 'datePreset',
            'listInvoices' => 'raisedPreset',
            'listLogEntries' => 'datePreset',
            'listRecoveryCases' => 'datePreset',
            'listSessions' => 'datePreset',
            'listShadowCharges' => 'datePreset',
            'listToolSessions' => 'startedPreset',
            'listUpcomingRenewals' => 'datePreset',
            'readInvoiceNeighbors' => 'raisedPreset',
            'readRecoveryCaseNeighbors' => 'datePreset',
            'readSessionNeighbors' => 'datePreset',
        ], $presets);
        $this->assertSame(['string', DatePreset::PATTERN], [$contract['components']['schemas']['datePreset']['type'], $contract['components']['schemas']['datePreset']['pattern']]);
    }

    public function test_the_list_of_people_names_for_each_filter_and_order_the_permission_its_refusal_asks(): void
    {
        $contract = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, 512, JSON_THROW_ON_ERROR);
        $named = [];
        foreach ($contract['paths']['/api/v1/people']['get']['parameters'] as $parameter) {
            if (isset($parameter['x-shownWith'])) {
                $named[$parameter['name']] = $parameter['x-shownWith'];
            }
        }
        $asked = [];
        foreach ((new \ReflectionClassConstant(ListPeopleRequest::class, 'FILTER_CLASSES'))->getValue() as $field => $class) {
            $asked[$field] = [$class->getVisibilityPermission()->value];
        }
        foreach ((new \ReflectionClassConstant(ListPeopleRequest::class, 'FILTER_PERMISSIONS'))->getValue() as $field => $permission) {
            $asked[$field] = [$permission->value];
        }
        // Asked of each certification the program grants, a holding limited to the program counting. A filter names
        // the every-record key alone, as its refusal does.
        $holdings = ['certifications.certificationHolding.view'];
        $asked['completedProgramId'] = $holdings;
        $asked['notCompletedProgramId'] = $holdings;
        $asked['holdsCertificationsToEnter'] = $holdings;
        $asked['savedMethod'] = ['money.paymentMethod.view'];
        $sort = $named['sort'];
        unset($named['sort']);
        ksort($named);
        ksort($asked);

        $this->assertSame($asked, $named);
        $this->assertSame(['legalName' => ['members.person.view'], '-legalName' => ['members.person.view'], 'createdAt' => ['members.person.view'], '-createdAt' => ['members.person.view']], $sort);
    }

    /**
     * The operations with what their filters ask written in, and the problems found.
     *
     * @param  list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>  $described  The operations.
     * @param  array<string, ?class-string>  $requests  Each one's request.
     * @return array{0: list<array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}>, 1: list<string>}
     */
    private function written(array $described, array $requests): array
    {
        $registry = new SchemaRegistry;
        $registry->reference('filteredSketch', FilteredSketch::class, static fn (): array => ['type' => 'object']);
        $registry->reference('sketchOwner', SketchOwner::class, static fn (): array => ['type' => 'object']);
        foreach (['filteredSketchList' => 'filteredSketch', 'sketchOwnerList' => 'sketchOwner'] as $list => $row) {
            $registry->reference($list, 'a page of '.$row, static fn (): array => ['type' => 'object', 'properties' => [
                'items' => ['type' => 'array', 'items' => SchemaRegistry::refTo($row)],
                'nextCursor' => ['type' => ['string', 'null']],
            ]]);
        }
        $registry->reference('listNeighbors', ListNeighbors::class, static fn (): array => ['type' => 'object']);
        $registry->reference('filteredSketchSort', 'the orders of sketches', static fn (): array => ['type' => 'string', 'enum' => ['title', '-title', 'price', '-price']]);

        return (new ListFilterSchemas)->written($described, $requests, $registry);
    }

    /**
     * The sample list of sketches.
     *
     * @return array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}
     */
    private static function sketches(): array
    {
        return self::list('listSketches', '/api/v1/sketches', 'filteredSketchList', ['search', 'priceFrom', 'noted', 'listNoted', 'paid', 'shared', 'sort']);
    }

    /**
     * The sample list's neighbors read.
     *
     * @return array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}
     */
    private static function neighbors(): array
    {
        $read = self::list('readSketchNeighbors', '/api/v1/sketches/{sketchId}/neighbors', 'listNeighbors', ['search', 'priceFrom', 'noted', 'listNoted', 'paid', 'shared', 'sort']);
        $read['pathParameters'] = ['sketchId' => ['schema' => ['type' => 'string']]];

        return $read;
    }

    /**
     * An operation as the describer writes it, with the query fields named, `sort` an order of sketches.
     *
     * @param  string  $operationId  Its id.
     * @param  string  $path  Its path.
     * @param  string  $answer  The schema it answers.
     * @param  list<string>  $fields  Its query fields.
     * @return array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}
     */
    private static function list(string $operationId, string $path, string $answer, array $fields): array
    {
        $parameters = [['$ref' => '#/components/parameters/callerAddress']];
        foreach ($fields as $field) {
            $parameters[] = ['name' => $field, 'in' => 'query', 'required' => false, 'schema' => $field === 'sort' ? SchemaRegistry::refTo('filteredSketchSort') : ['type' => 'string']];
        }
        $parameters[] = ['$ref' => '#/components/parameters/cursor'];

        return ['method' => 'get', 'path' => $path, 'tag' => 'sketches', 'operationId' => $operationId, 'pathParameters' => [], 'operation' => [
            'x-permission' => 'members.personList.view',
            'parameters' => $parameters,
            'responses' => ['200' => ['content' => ['application/json' => ['schema' => SchemaRegistry::refTo($answer)]]]],
        ]];
    }

    /**
     * What an operation's query fields ask, by name, null for one that asks nothing.
     *
     * @param  array<string, mixed>  $operation  The operation as written.
     * @return array<string, mixed>
     */
    private static function shownWith(array $operation): array
    {
        $asked = [];
        foreach ($operation['parameters'] as $parameter) {
            if (isset($parameter['name'])) {
                $asked[$parameter['name']] = $parameter['x-shownWith'] ?? null;
            }
        }

        return $asked;
    }
}
