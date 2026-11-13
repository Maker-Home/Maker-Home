<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractComparison;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractDifference;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * Until the phase gate, every operation that has a route is compared with its designed entry, on what a
 * caller depends on, and each difference is reported as operation, where, designed and built
 * (docs/design.md D153, D171).
 */
final class ContractComparisonTest extends TestCase
{
    public function test_the_operations_built_so_far_are_as_the_designed_contract_has_them(): void
    {
        $files = new ContractFiles(dirname(base_path()));
        $built = $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);
        $result = $this->app->make(ContractComparison::class)->compare(ContractFiles::read($files->contractPath()), ContractFiles::decode(ContractFiles::encode($built)));

        $this->assertSame([], array_map(static fn (ContractDifference $difference): string => $difference->line(), $result['differences']), 'mh api generate --tag=<tag> prints the same lines.');
    }

    public function test_a_contract_does_not_differ_from_itself(): void
    {
        $contract = $this->samples();

        $result = $this->compare($contract, $contract);

        $this->assertSame(6, $result['compared']);
        $this->assertSame([], $result['differences']);
    }

    public function test_wording_examples_and_order_are_not_compared(): void
    {
        $built = $this->samples();
        $designed = $built;
        $designed['paths']['/api/v1/sketches']['post']['summary'] = 'Other words';
        $designed['paths']['/api/v1/sketches']['post']['description'] = 'More words.';
        $designed['components']['schemas']['sketchAnswer']['examples'] = [['title' => 'An example']];
        $designed['components']['schemas']['sketchAnswer']['properties']['title']['description'] = 'Other words.';
        $designed['components']['schemas']['sketchAnswer']['properties'] = array_reverse($designed['components']['schemas']['sketchAnswer']['properties'], true);
        $designed['components']['schemas']['makeSketchRequest']['required'] = ['kind', 'title'];
        $designed['paths']['/api/v1/sketches']['get']['parameters'] = array_reverse($designed['paths']['/api/v1/sketches']['get']['parameters']);
        $designed['paths']['/api/v1/sketches']['post']['responses']['403']['x-refusalCodes'] = array_reverse($designed['paths']['/api/v1/sketches']['post']['responses']['403']['x-refusalCodes']);
        $designed['components']['schemas']['sketchTag'] = ['type' => 'object', 'additionalProperties' => false, 'required' => ['label', 'weight'], 'properties' => [
            'label' => ['type' => 'string'], 'weight' => ['type' => 'integer'],
        ]];

        $this->assertSame([], $this->compare($designed, $built)['differences']);
    }

    public function test_each_difference_is_reported_as_operation_where_designed_and_built(): void
    {
        $built = $this->samples();
        $designed = $built;
        $designed['paths']['/api/v1/sketches']['post']['x-permission'] = 'members.person.update';
        $designed['paths']['/api/v1/sketches']['post']['tags'] = ['people'];
        unset($designed['components']['schemas']['makeSketchRequest']['properties']['code']);
        $designed['components']['schemas']['makeSketchRequest']['properties']['title']['maxLength'] = 80;
        $designed['components']['schemas']['sketchAnswer']['properties']['views']['type'] = 'string';
        $designed['components']['schemas']['sketchOwner']['properties']['email']['x-visibility'] = 'admin';
        $designed['components']['schemas']['sketchKind']['enum'] = ['draft', 'final', 'lost'];
        $designed['paths']['/api/v1/sketches']['post']['responses']['422']['x-refusalCodes'] = ['unknownReference', 'sameRecord'];
        $designed['paths']['/api/v1/sketches/{sketchId}']['delete']['responses']['200'] = $designed['paths']['/api/v1/sketches/{sketchId}']['delete']['responses']['204'];
        unset($designed['paths']['/api/v1/sketches/{sketchId}']['delete']['responses']['204']);
        $designed['components']['parameters']['cursor']['schema']['maxLength'] = 256;

        $lines = array_map(static fn (ContractDifference $difference): string => $difference->line(), $this->compare($designed, $built)['differences']);

        $this->assertSame([
            'removeSketch (DELETE /api/v1/sketches/{sketchId})  responses.200  designed {"content":[],"schema":null}  built (none)',
            'removeSketch (DELETE /api/v1/sketches/{sketchId})  responses.204  designed (none)  built {"content":[],"schema":null}',
            'readSketchKind (GET /api/v1/sketchKinds/{sketchKind})  parameters.path:sketchKind.enum  designed ["draft","final","lost"]  built ["draft","final"]',
            'listSketches (GET /api/v1/sketches)  parameters.query:cursor.maxLength  designed 256  built 512',
            'listSketches (GET /api/v1/sketches)  parameters.query:kind.enum  designed ["draft","final","lost"]  built ["draft","final"]',
            'listSketches (GET /api/v1/sketches)  responses.200.items[].kind.enum  designed ["draft","final","lost"]  built ["draft","final"]',
            'listSketches (GET /api/v1/sketches)  responses.200.items[].owner.email.x-visibility  designed "admin"  built "profile"',
            'listSketches (GET /api/v1/sketches)  responses.200.items[].views.type  designed ["string"]  built ["integer"]',
            'readSketch (GET /api/v1/sketches/{sketchId})  responses.200.kind.enum  designed ["draft","final","lost"]  built ["draft","final"]',
            'readSketch (GET /api/v1/sketches/{sketchId})  responses.200.owner.email.x-visibility  designed "admin"  built "profile"',
            'readSketch (GET /api/v1/sketches/{sketchId})  responses.200.views.type  designed ["string"]  built ["integer"]',
            'makeSketch (POST /api/v1/sketches)  body.code  designed (none)  built {"type":["string"],"pattern":"^[A-Z]{3}$"}',
            'makeSketch (POST /api/v1/sketches)  body.kind.enum  designed ["draft","final","lost"]  built ["draft","final"]',
            'makeSketch (POST /api/v1/sketches)  body.title.maxLength  designed 80  built 100',
            'makeSketch (POST /api/v1/sketches)  responses.201.kind.enum  designed ["draft","final","lost"]  built ["draft","final"]',
            'makeSketch (POST /api/v1/sketches)  responses.201.owner.email.x-visibility  designed "admin"  built "profile"',
            'makeSketch (POST /api/v1/sketches)  responses.201.views.type  designed ["string"]  built ["integer"]',
            'makeSketch (POST /api/v1/sketches)  responses.422.refusalCodes  designed ["sameRecord","unknownReference"]  built ["unknownReference"]',
            'makeSketch (POST /api/v1/sketches)  tag  designed "people"  built "sketches"',
            'makeSketch (POST /api/v1/sketches)  x-permission  designed "members.person.update"  built "members.person.create"',
        ], $lines);
    }

    public function test_an_operation_the_designed_contract_lacks_or_names_otherwise_is_one_difference(): void
    {
        $built = $this->samples();
        $designed = $built;
        unset($designed['paths']['/api/v1/sketchNotices']);
        $designed['paths']['/api/v1/sketchKinds/{kind}'] = $designed['paths']['/api/v1/sketchKinds/{sketchKind}'];
        unset($designed['paths']['/api/v1/sketchKinds/{sketchKind}']);

        $lines = array_map(static fn (ContractDifference $difference): string => $difference->line(), $this->compare($designed, $built)['differences']);

        $this->assertSame([
            'readSketchKind (GET /api/v1/sketchKinds/{sketchKind})  operation  designed "GET /api/v1/sketchKinds/{kind}" is this operation  built "GET /api/v1/sketchKinds/{sketchKind}"',
            'receiveSketchNotice (POST /api/v1/sketchNotices)  operation  designed (none)  built "POST /api/v1/sketchNotices"',
        ], $lines);
    }

    public function test_a_coder_compares_only_the_operations_of_a_tag_or_named(): void
    {
        $built = $this->samples();
        $designed = $built;
        $designed['paths']['/api/v1/sketches']['post']['x-freshProof'] = 'each';
        $designed['paths']['/api/v1/sketches']['get']['x-freshProof'] = 'each';

        $this->assertSame(0, $this->compare($designed, $built, ['people'])['compared']);
        $this->assertCount(2, $this->compare($designed, $built, [SampleSketches::TAG])['differences']);
        $named = $this->compare($designed, $built, [], ['makeSketch']);
        $this->assertSame(1, $named['compared']);
        $this->assertSame('x-freshProof', $named['differences'][0]->where);
    }

    /**
     * Compare two contracts.
     *
     * @param  array<string, mixed>  $designed  The designed one.
     * @param  array<string, mixed>  $built  The built one.
     * @param  list<string>  $tags  Only these tags.
     * @param  list<string>  $operations  Only these operations.
     * @return array{compared: int, differences: list<ContractDifference>}
     */
    private function compare(array $designed, array $built, array $tags = [], array $operations = []): array
    {
        return $this->app->make(ContractComparison::class)->compare($designed, $built, $tags, $operations);
    }

    /**
     * The samples' contract, decoded.
     *
     * @return array<string, mixed>
     */
    private function samples(): array
    {
        return ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate(SampleSketches::register($this->app), SampleSketches::frame())));
    }
}
