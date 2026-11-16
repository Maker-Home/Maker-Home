<?php

declare(strict_types=1);

namespace Tests\Feature\Shops;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Models\People\Person;
use App\Models\Shops\Shop;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Shops, tools and areas through their operations (docs/design.md ACC-29, ACC-12): each made, read,
 * listed, changed and retired by a system admin as the operations declare, a retired one read and listed
 * and taking no change, one in use not retired, a repeat with one idempotency key making one record, and
 * an undeclared or blank field refused.
 */
final class ShopOperationsTest extends ShopsTestCase
{
    public function test_a_shop_is_made_renamed_listed_and_retired_and_then_takes_no_change(): void
    {
        $admin = $this->manager();
        $shopId = $this->shop($admin['headers']);

        $renamed = $this->callOperation('PATCH', '/api/v1/shops/'.$shopId, ['name' => 'Wood shop '.$shopId], $admin['headers'])->assertStatus(200);
        $this->assertAnswersAsDeclared($renamed);
        $this->assertStringContainsString('no-store', (string) $renamed->headers->get('Cache-Control'));
        $this->assertSame('Wood shop '.$shopId, $renamed->json('name'));
        $retired = $this->callOperation('DELETE', '/api/v1/shops/'.$shopId, headers: $admin['headers'])->assertStatus(200);
        $this->assertNotNull($retired->json('retiredAt'));
        $this->assertSame($retired->json('retiredAt'), $this->callOperation('DELETE', '/api/v1/shops/'.$shopId, headers: $admin['headers'])->assertStatus(200)->json('retiredAt'), 'Retiring again answers as the first time.');
        $this->callOperation('PATCH', '/api/v1/shops/'.$shopId, ['name' => 'Again'], $admin['headers'])->assertStatus(404);
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Saw', 'shopId' => $shopId], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertContains($shopId, $this->allShops($admin['headers']), 'A retired shop is still listed.');
    }

    public function test_a_shop_with_a_tool_and_a_tool_with_hardware_are_still_in_use(): void
    {
        $admin = $this->manager();
        $shopId = $this->shop($admin['headers']);
        $toolId = $this->tool($admin['headers'], $shopId);
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'tool', $toolId)->assertStatus(200);

        $this->assertAnswersAsDeclared($this->callOperation('DELETE', '/api/v1/shops/'.$shopId, headers: $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'stillInUse'));
        $this->callOperation('DELETE', '/api/v1/tools/'.$toolId, headers: $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'stillInUse');
        $this->callOperation('DELETE', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/tools/'.$toolId, headers: $admin['headers'])->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/shops/'.$shopId, headers: $admin['headers'])->assertStatus(200);
    }

    public function test_a_tool_is_made_in_a_shop_and_an_area_read_changed_and_listed_by_its_filters(): void
    {
        $admin = $this->manager();
        $shopId = $this->shop($admin['headers']);
        $areaId = $this->area($admin['headers'], $shopId);
        $made = $this->callOperation('POST', '/api/v1/tools', ['name' => 'Laser cutter', 'shopId' => $shopId, 'areaId' => $areaId], $admin['headers'])->assertStatus(201);
        $this->assertAnswersAsDeclared($made);
        $toolId = (string) $made->json('id');
        $this->assertSame([$shopId, $areaId, true, null], [$made->json('shop.id'), $made->json('area.id'), $made->json('inService'), $made->json('outOfServiceReason')]);
        $other = $this->tool($admin['headers'], $shopId);

        $read = $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $admin['headers'])->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $this->assertSame([], $read->json('hardware'), 'A tool\'s read carries the hardware located there, none yet.');
        $this->assertSame([$toolId], $this->ids($this->callOperation('GET', '/api/v1/tools?areaId='.$areaId, headers: $admin['headers'])));
        $this->assertEqualsCanonicalizing([$toolId, $other], $this->ids($this->callOperation('GET', '/api/v1/tools?shopId='.$shopId, headers: $admin['headers'])));

        $changed = $this->callOperation('PATCH', '/api/v1/tools/'.$toolId, ['areaId' => null], $admin['headers'])->assertStatus(200);
        $this->assertNull($changed->json('area'));
        $this->assertSame($shopId, $changed->json('shop.id'), 'What is not sent is not changed.');
        $this->callOperation('PATCH', '/api/v1/tools/'.$toolId, ['name' => ''], $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', '/api/v1/tools/'.$toolId, ['colour' => 'red'], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/tools', ['name' => 'Lathe', 'kind' => 'machine'], $admin['headers'])->assertStatus(400);
        $this->callOperation('POST', '/api/v1/tools', ['name' => ''], $admin['headers'])->assertStatus(400);
        $this->callOperation('PATCH', '/api/v1/tools/'.$toolId, ['areaId' => $this->ids->next()->value], $admin['headers'])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_an_area_is_marked_an_outside_door_and_listed_by_it(): void
    {
        $admin = $this->manager();
        $shopId = $this->shop($admin['headers']);
        $door = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Back door', 'shopId' => $shopId, 'outsideDoor' => true], $admin['headers'])->assertStatus(201)->assertJsonPath('outsideDoor', true)->json('id');
        $room = $this->area($admin['headers'], $shopId);

        $this->assertSame([$door], $this->ids($this->callOperation('GET', '/api/v1/areas?shopId='.$shopId.'&outsideDoor=true', headers: $admin['headers'])));
        $this->assertSame([$room], $this->ids($this->callOperation('GET', '/api/v1/areas?shopId='.$shopId.'&outsideDoor=false', headers: $admin['headers'])));
        $read = $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $this->assertFalse($read->json('outsideDoor'));
        $this->callOperation('PATCH', '/api/v1/areas/'.$room, ['outsideDoor' => true], $admin['headers'])->assertStatus(200)->assertJsonPath('outsideDoor', true);
        $this->callOperation('DELETE', '/api/v1/areas/'.$room, headers: $admin['headers'])->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/areas/'.$room, ['name' => 'Again'], $admin['headers'])->assertStatus(404);
        $this->callOperation('PUT', '/api/v1/areas/'.$room.'/outOfServiceMark', ['reason' => 'Gone'], $admin['headers'])->assertStatus(404);
        $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->assertStatus(200);
    }

    public function test_a_repeat_with_the_same_idempotency_key_makes_one_record(): void
    {
        $admin = $this->manager();
        $name = 'Shop '.$this->ids->next()->value;
        $headers = [...$admin['headers'], 'Idempotency-Key' => 'shop-'.$this->ids->next()->value];

        $first = $this->callOperation('POST', '/api/v1/shops', ['name' => $name], $headers)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/shops', ['name' => $name], $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, $this->stored(Shop::class)->where('name', $name)->count());
        $tool = [...$admin['headers'], 'Idempotency-Key' => 'tool-'.$this->ids->next()->value];
        $this->assertSame(
            $this->callOperation('POST', '/api/v1/tools', ['name' => 'Repeated tool'], $tool)->assertStatus(201)->json('id'),
            $this->callOperation('POST', '/api/v1/tools', ['name' => 'Repeated tool'], $tool)->assertStatus(201)->json('id'),
        );
    }

    public function test_a_viewer_reads_and_may_change_nothing_and_another_persons_id_is_not_found_as_none(): void
    {
        $admin = $this->manager();
        $viewer = $this->admin([Area::Access->value => Level::View]);
        $toolId = $this->tool($admin['headers']);
        $person = $this->app->make(PersonFixture::class)->person();
        $this->assertInstanceOf(Person::class, $person);

        $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $viewer['headers'])->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/tools/'.$toolId, ['name' => 'X'], $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', '/api/v1/tools/'.$toolId.'/outOfServiceMark', ['reason' => 'X'], $viewer['headers'])->assertStatus(403);
        $this->callOperation('POST', '/api/v1/shops', ['name' => 'X'], $viewer['headers'])->assertStatus(403);
        $this->callOperation('GET', '/api/v1/tools', headers: $this->callers->withPersonalToken()['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        foreach (['/api/v1/tools/', '/api/v1/areas/'] as $path) {
            $nobody = $this->callOperation('GET', $path.$this->ids->next()->value, headers: $admin['headers'])->assertStatus(404);
            $someone = $this->callOperation('GET', $path.$person->public_id, headers: $admin['headers'])->assertStatus(404);
            $this->assertSame($nobody->json('error'), $someone->json('error'));
        }
        $this->callOperation('PATCH', '/api/v1/shops/'.$person->public_id, ['name' => 'X'], $admin['headers'])->assertStatus(404);
    }

    public function test_the_reads_cost_a_fixed_number_of_statements(): void
    {
        $admin = $this->manager();
        $toolId = $this->tool($admin['headers'], $this->shop($admin['headers']));
        $counts = [];
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            // The statements of the record and the hardware there; whose name each piece's adder is, is the answer writer's.
            if (preg_match('/"(tools|areas|shops|hardware|integration_keys|key_activity)"/', $query->sql) === 1) {
                $statements++;
            }
        });
        foreach ([1, 3] as $more) {
            for ($i = 0; $i < $more; $i++) {
                $piece = $this->addReader($admin['headers']);
                $this->locate($admin['headers'], $piece['id'], 'tool', $toolId)->assertStatus(200);
            }
            $before = $statements;
            $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $admin['headers'])->assertStatus(200);
            $counts[] = $statements - $before;
        }

        $this->assertSame($counts[0], $counts[1], 'Two more pieces cost no more statements of the tool and its hardware.');
    }

    /**
     * Every shop's id, page after page.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function allShops(array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/shops?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            array_push($ids, ...$this->ids($page));
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }
}
