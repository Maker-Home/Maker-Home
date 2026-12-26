<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use Database\Fixtures\AccessBenchFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\CountsStatements;

/** Tools and areas through their operations (ACC-29, ACC-12). */
final class AreaOperationsTest extends AreasTestCase
{
    use CountsStatements;

    public function test_an_area_is_made_inside_another_read_listed_changed_and_retired_and_then_takes_no_change(): void
    {
        $admin = $this->manager();
        $building = $this->area($admin['headers']);
        $made = $this->callOperation('POST', '/api/v1/areas', ['name' => 'Wood shop', 'parentId' => $building], $admin['headers'])->assertStatus(201);
        $this->assertRespondsAsDeclared($made);
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $shopId = (string) $made->json('id');
        $this->assertSame([$building, null, null, true], [$made->json('parent.id'), $made->json('address'), $made->json('addressInheritedFrom'), $made->json('inService')]);
        $other = $this->area($admin['headers']);

        $read = $this->callOperation('GET', '/api/v1/areas/'.$shopId, headers: $admin['headers'])->assertStatus(200);
        $this->assertRespondsAsDeclared($read);
        $this->assertSame([], $read->json('hardware'), 'An area\'s read carries the hardware located there, none yet.');
        $this->assertSame([$shopId], $this->ids($this->callOperation('GET', '/api/v1/areas?parentId='.$building, headers: $admin['headers'])), 'The areas directly inside one.');
        $this->assertSame([], $this->ids($this->callOperation('GET', '/api/v1/areas?parentId='.$this->ids->next()->value, headers: $admin['headers'])));
        $renamed = $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$shopId, ['name' => 'Wood shop '.$shopId], $admin['headers'])->assertStatus(200);
        $this->assertSame(['Wood shop '.$shopId, $building], [$renamed->json('name'), $renamed->json('parent.id')], 'What is not sent is not changed.');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$shopId, ['parentId' => $other], $admin['headers'])->assertStatus(200)->assertJsonPath('parent.id', $other);
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$shopId, ['parentId' => null], $admin['headers'])->assertStatus(200)->assertJsonPath('parent', null);
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$shopId, ['name' => ''], $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$shopId, ['outsideDoor' => true], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/areas', ['name' => 'Back door', 'shopId' => $building], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/areas', ['name' => ''], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/areas', ['name' => 'Room', 'parentId' => $this->ids->next()->value], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $retired = $this->callOperationFromRead('POST', '/api/v1/areas/'.$shopId.'/retire', [], headers: $admin['headers'])->assertStatus(200);
        $this->assertNotNull($retired->json('retiredAt'));
        $this->assertSame($retired->json('retiredAt'), $this->callOperationFromRead('POST', '/api/v1/areas/'.$shopId.'/retire', [], headers: $admin['headers'])->assertStatus(200)->json('retiredAt'), 'Retiring again answers as the first time.');
        $this->callOperationFromRead('PATCH', '/api/v1/areas/'.$shopId, ['name' => 'Again'], $admin['headers'])->assertStatus(404);
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$shopId.'/takeOutOfService', ['reason' => 'Gone'], $admin['headers'])->assertStatus(404);
        $this->callOperation('GET', '/api/v1/areas/'.$shopId, headers: $admin['headers'])->assertStatus(200);
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Saw', 'areaId' => $shopId], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_the_list_leaves_a_retired_area_out_and_gives_the_retired_ones_alone_where_asked(): void
    {
        $admin = $this->manager();
        $building = $this->area($admin['headers']);
        $kept = $this->area($admin['headers'], $building);
        $gone = $this->area($admin['headers'], $building);
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$gone.'/retire', [], headers: $admin['headers'])->assertStatus(200);

        $this->assertSame([$kept], $this->ids($this->callOperation('GET', '/api/v1/areas?parentId='.$building, headers: $admin['headers'])), 'Left out, the list gives the areas not retired.');
        $this->assertSame([$kept], $this->ids($this->callOperation('GET', '/api/v1/areas?retired=false&parentId='.$building, headers: $admin['headers'])));
        $this->assertSame([$gone], $this->ids($this->callOperation('GET', '/api/v1/areas?retired=true&parentId='.$building, headers: $admin['headers'])), 'Asked, it gives the retired ones alone.');
        $this->callOperation('GET', '/api/v1/areas?retired=yes', headers: $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_an_area_inside_a_tool_in_it_and_hardware_at_it_each_keep_it_from_being_retired(): void
    {
        $admin = $this->manager();
        $cases = [
            'an area inside it' => fn (string $areaId): string => '/api/v1/areas/'.$this->area($admin['headers'], $areaId),
            'a tool in it' => fn (string $areaId): string => '/api/v1/tools/'.$this->tool($admin['headers'], $areaId),
            'hardware located at it' => function (string $areaId) use ($admin): string {
                $reader = $this->addReader($admin['headers']);
                $this->locate($admin['headers'], $reader['id'], 'area', $areaId)->assertStatus(200);

                return '/api/v1/hardware/'.$reader['id'];
            },
        ];
        foreach ($cases as $case => $make) {
            $areaId = $this->area($admin['headers']);
            $in = $make($areaId);

            $refused = $this->callOperationFromRead('POST', '/api/v1/areas/'.$areaId.'/retire', [], headers: $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'stillInUse');
            $this->assertRespondsAsDeclared($refused);
            // An area inside is retired by its own act; a tool and a piece of hardware are retired by a DELETE.
            $retiresInside = str_starts_with($in, '/api/v1/areas/') ? ['POST', $in.'/retire', []] : ['DELETE', $in, null];
            $this->callOperationFromRead($retiresInside[0], $retiresInside[1], $retiresInside[2], $admin['headers'])->assertStatus(200);
            $this->assertNotNull($this->callOperationFromRead('POST', '/api/v1/areas/'.$areaId.'/retire', [], headers: $admin['headers'])->assertStatus(200)->json('retiredAt'), $case);
        }
    }

    public function test_a_tool_is_made_in_an_area_read_changed_and_listed_with_the_areas_inside(): void
    {
        $admin = $this->manager();
        [$building, $shop, $room] = $this->chain($admin['headers'], 3);
        $made = $this->callOperation('POST', '/api/v1/tools', ['name' => AccessBenchFixture::LASER, 'areaId' => $room], $admin['headers'])->assertStatus(201);
        $this->assertRespondsAsDeclared($made);
        $toolId = (string) $made->json('id');
        $this->assertSame([$room, true, null, null], [$made->json('area.id'), $made->json('inService'), $made->json('outOfServiceReason'), $made->json('outOfServiceInheritedFrom')]);
        $this->assertArrayNotHasKey('shop', (array) $made->json());
        $atShop = $this->tool($admin['headers'], $shop);
        $elsewhere = $this->tool($admin['headers'], $this->area($admin['headers']));

        $read = $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $admin['headers'])->assertStatus(200);
        $this->assertRespondsAsDeclared($read);
        $this->assertSame([], $read->json('hardware'));
        $this->assertSame([$toolId], $this->ids($this->callOperation('GET', '/api/v1/tools?areaId='.$room, headers: $admin['headers'])));
        $inBuilding = $this->ids($this->callOperation('GET', '/api/v1/tools?areaId='.$building, headers: $admin['headers']));
        $this->assertEqualsCanonicalizing([$toolId, $atShop], $inBuilding, 'An area\'s tools and those of every area inside it.');
        $this->assertNotContains($elsewhere, $inBuilding);

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$toolId, ['areaId' => null], $admin['headers'])->assertStatus(200);
        $this->assertSame([null, AccessBenchFixture::LASER], [$changed->json('area'), $changed->json('name')], 'What is not sent is not changed.');
        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$toolId, ['name' => ''], $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$toolId, ['shopId' => $building], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Lathe', 'type' => 'machine'], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/tools', ['name' => ''], $admin['headers'])->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$toolId, ['areaId' => $this->ids->next()->value], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_each_read_and_list_costs_the_same_statements_at_one_level_as_at_four(): void
    {
        $admin = $this->manager();
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            // The statements of the records and the areas above; whose name each piece's adder is, is the answer writer's.
            if (preg_match('/"(tools|areas|hardware|integration_keys|key_activity)"|FROM areas/', $query->sql) === 1) {
                $statements++;
            }
        });
        $counts = [];
        foreach ([1, 4] as $levels) {
            $chain = $this->chain($admin['headers'], $levels);
            $deepest = $chain[$levels - 1];
            $toolId = $this->tool($admin['headers'], $deepest);
            $piece = $this->addReader($admin['headers']);
            $this->locate($admin['headers'], $piece['id'], 'tool', $toolId)->assertStatus(200);
            $this->callOperationFromRead('POST', '/api/v1/areas/'.$chain[0].'/takeOutOfService', ['reason' => 'Closed'], $admin['headers'])->assertStatus(200);
            $reads = [
                '/api/v1/areas/'.$deepest,
                '/api/v1/areas?inService=false',
                '/api/v1/tools/'.$toolId,
                '/api/v1/tools?areaId='.$chain[0],
                '/api/v1/hardware?areaId='.$chain[0],
            ];
            foreach ($reads as $index => $read) {
                $before = $statements;
                $this->callOperation('GET', $read, headers: $admin['headers'])->assertStatus(200);
                $counts[$index][$levels] = $statements - $before;
            }
        }

        foreach ($counts as $index => $byLevels) {
            $this->assertSame($byLevels[1] ?? null, $byLevels[4], 'Read '.$index.' costs no more four levels down.');
        }
    }

    public function test_a_page_of_four_tools_reads_their_areas_in_the_statements_of_one(): void
    {
        $admin = $this->manager();
        $building = $this->area($admin['headers']);
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/tools?areaId='.$building, headers: $admin['headers'])->assertStatus(200);
        $this->tool($admin['headers'], $this->area($admin['headers'], $building));
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(1, 3) as $more) {
            $this->tool($admin['headers'], $this->area($admin['headers'], $this->area($admin['headers'], $building)));
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four tools, each in an area of its own, cost what one does.');
    }
}
