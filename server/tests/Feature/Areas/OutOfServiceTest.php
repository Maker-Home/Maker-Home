<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Contracts\People\PersonMerger;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Reauthentication;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\SignIn\ReauthenticationService;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Badges\BadgeCodes;
use Tests\Support\Badges\PhoneKey;

/**
 * Out of service, and what the access record keeps (docs/design.md ACC-12, ACC-13, R598, HW-5, D285): a
 * mark on a tool or an area turns `inService` false on it and in the own read of the hardware located
 * there, with the reason; the access check from that hardware is refused with `outOfService` and both
 * lines, while a code nobody holds is still unknown; hardware located nowhere is untouched; lifting the
 * mark restores all, and asks a recent reauthentication where making it asks none (SEC-59). A mark on an area reads on everything inside it, with the area it is from, and an own
 * mark nearer wins. Each access record keeps where the hardware was located then, and a later move
 * changes no row.
 */
final class OutOfServiceTest extends AreasTestCase
{
    /** Each person's badge, a phone enrolled for them at their first code. */
    private ?BadgeCodes $badges = null;

    public function test_a_mark_turns_the_tool_and_its_hardware_out_of_service_and_refuses_the_check_until_it_is_lifted(): void
    {
        $admin = $this->manager();
        $toolId = $this->tool($admin['headers']);
        $reader = $this->reader($admin['headers']);
        $elsewhere = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'tool', $toolId)->assertStatus(200);
        $holder = $this->member();

        $marked = $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/takeOutOfService', ['reason' => 'Blade being replaced today'], $admin['headers'])->assertStatus(200);
        $this->assertAnswersAsDeclared($marked);
        $this->assertSame([false, 'Blade being replaced today'], [$marked->json('inService'), $marked->json('outOfServiceReason')]);
        $this->assertNotNull($marked->json('outOfServiceSince'));
        $own = $this->current($reader['key'])->assertStatus(200);
        $this->assertSame([false, 'Blade being replaced today', $toolId], [$own->json('hardware.inService'), $own->json('hardware.outOfServiceReason'), $own->json('hardware.location.id')]);
        $this->assertArrayNotHasKey('inService', (array) $own->json(), 'The two fields are inside hardware alone.');
        $refused = $this->check($this->badgeOf($holder), $reader['key']);
        $this->assertSame([false, 'outOfService', 'Out of service', 'Blade being replaced'], [$refused->json('allowed'), $refused->json('reason'), $refused->json('line1'), $refused->json('line2')]);
        $this->assertSame('credentialUnknown', $this->check(PhoneKey::make()->code($this->ids->next()->value, $this->ids->next()->value, now()->getTimestamp()), $reader['key'])->json('reason'));
        $this->assertTrue($this->check($this->badgeOf($holder), $elsewhere['key'])->json('allowed'), 'Hardware located nowhere is untouched.');
        $this->assertTrue($this->current($elsewhere['key'])->json('hardware.inService'));

        $again = $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/takeOutOfService', ['reason' => 'Waiting for a part'], $admin['headers'])->assertStatus(200);
        $this->assertSame($marked->json('outOfServiceSince'), $again->json('outOfServiceSince'), 'A new reason keeps when the mark was made.');
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/takeOutOfService', ['reason' => "Two\nlines"], $admin['headers'])->assertStatus(400);
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/takeOutOfService', ['reason' => ''], $admin['headers'])->assertStatus(400);
        $lifted = $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/returnToService', headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([true, null, null], [$lifted->json('inService'), $lifted->json('outOfServiceReason'), $lifted->json('outOfServiceSince')]);
        $this->assertTrue($this->current($reader['key'])->json('hardware.inService'));
        $this->assertTrue($this->check($this->badgeOf($holder), $reader['key'])->json('allowed'));
    }

    public function test_returning_a_tool_or_an_area_to_service_asks_a_recent_reauthentication_and_taking_one_out_asks_none(): void
    {
        $admin = $this->manager();
        $toolId = $this->tool($admin['headers']);
        $areaId = $this->area($admin['headers']);
        $this->reauthentications->given = false;

        foreach (['tools/'.$toolId => 'returnToolToService', 'areas/'.$areaId => 'returnAreaToService'] as $path => $operationId) {
            $this->callOperationFromRead('PUT', '/api/v1/'.$path.'/outOfServiceMark', ['reason' => 'Belt off'], $admin['headers'])->assertStatus(200)->assertJsonPath('inService', false);
            $this->callOperationFromRead('DELETE', '/api/v1/'.$path.'/outOfServiceMark', headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
            $this->assertContains([Reauthentication::Recent, $operationId, [explode('/', $path)[1]]], $this->reauthentications->asked, 'A standing reauthentication is asked, not one for this call alone.');
        }
        $this->assertFalse($this->stored(Area::class)->where('public_id', $areaId)->firstOrFail()->inService(), 'A refused return leaves the mark.');

        $this->reauthentications->given = true;
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/returnToService', headers: $admin['headers'])->assertStatus(200)->assertJsonPath('inService', true);
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$areaId.'/returnToService', headers: $admin['headers'])->assertStatus(200)->assertJsonPath('inService', true);
    }

    public function test_a_key_that_holds_the_mark_takes_a_tool_or_an_area_out_of_service_and_returns_it_standing_for_a_reauthentication(): void
    {
        $admin = $this->admin([CatalogueArea::System->value => Level::Manage, CatalogueArea::Access->value => Level::Manage]);
        $toolId = $this->tool($admin['headers']);
        $areaId = $this->area($admin['headers']);
        $key = $this->withKey($this->makeKey($admin['headers'], ['access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService'])['key']);
        // The real records of reauthentications, by which a key alone stands for one.
        $this->app->instance(ReauthenticationVerifier::class, $this->app->make(ReauthenticationService::class));

        foreach (['tools/'.$toolId, 'areas/'.$areaId] as $path) {
            $this->callOperationFromRead('PUT', '/api/v1/'.$path.'/outOfServiceMark', ['reason' => 'Belt off'], $key)->assertStatus(200)->assertJsonPath('inService', false);
            $this->callOperationFromRead('DELETE', '/api/v1/'.$path.'/outOfServiceMark', headers: $key)->assertStatus(200)->assertJsonPath('inService', true);
        }
        $this->assertTrue($this->stored(Tool::class)->where('public_id', $toolId)->firstOrFail()->inService());
        $this->assertTrue($this->stored(Area::class)->where('public_id', $areaId)->firstOrFail()->inService());
    }

    public function test_an_area_marked_out_of_service_refuses_the_check_there_too(): void
    {
        $admin = $this->manager();
        $areaId = $this->area($admin['headers']);
        $reader = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $areaId)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$areaId.'/takeOutOfService', ['reason' => 'Lock broken'], $admin['headers'])->assertStatus(200);

        $this->assertSame(['outOfService', 'Lock broken'], [$this->check($this->badgeOf($this->member()), $reader['key'])->json('reason'), $this->check($this->badgeOf($this->member()), $reader['key'])->json('line2')]);
        $this->assertFalse($this->stored(Area::class)->where('public_id', $areaId)->firstOrFail()->inService());
    }

    public function test_a_mark_at_the_top_reads_on_everything_inside_and_refuses_a_check_three_levels_down(): void
    {
        $admin = $this->manager();
        [$site, $building, $shop, $room] = $this->chain($admin['headers'], 4);
        $toolId = $this->tool($admin['headers'], $room);
        $atRoom = $this->reader($admin['headers']);
        $atTool = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $atRoom['id'], 'area', $room)->assertStatus(200);
        $this->locate($admin['headers'], $atTool['id'], 'tool', $toolId)->assertStatus(200);
        $holder = $this->member();
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$site.'/takeOutOfService', ['reason' => 'Power cut on the site'], $admin['headers'])->assertStatus(200);

        foreach ([$building, $shop, $room] as $inside) {
            $read = $this->callOperation('GET', '/api/v1/areas/'.$inside, headers: $admin['headers'])->assertStatus(200);
            $this->assertAnswersAsDeclared($read);
            $this->assertSame([false, 'Power cut on the site', $site], [$read->json('inService'), $read->json('outOfServiceReason'), $read->json('outOfServiceInheritedFrom.id')]);
        }
        $own = $this->callOperation('GET', '/api/v1/areas/'.$site, headers: $admin['headers']);
        $this->assertSame([false, null], [$own->json('inService'), $own->json('outOfServiceInheritedFrom')], 'The mark is the site\'s own.');
        $tool = $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $admin['headers']);
        $this->assertSame([false, 'Power cut on the site', $site], [$tool->json('inService'), $tool->json('outOfServiceReason'), $tool->json('outOfServiceInheritedFrom.id')]);
        foreach ([$atRoom, $atTool] as $reader) {
            $this->assertSame([false, 'Power cut on the site'], [$this->current($reader['key'])->json('hardware.inService'), $this->current($reader['key'])->json('hardware.outOfServiceReason')]);
            $refused = $this->check($this->badgeOf($holder), $reader['key']);
            $this->assertSame(['outOfService', 'Out of service', 'Power cut on the sit'], [$refused->json('reason'), $refused->json('line1'), $refused->json('line2')]);
        }

        $this->callOperationFromRead('POST', '/api/v1/areas/'.$shop.'/takeOutOfService', ['reason' => 'Dust collector off'], $admin['headers'])->assertStatus(200);
        $this->assertSame(['Dust collector off', $shop], [$this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('outOfServiceReason'), $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('outOfServiceInheritedFrom.id')], 'The nearest mark is in force.');
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/takeOutOfService', ['reason' => 'Belt off'], $admin['headers'])->assertStatus(200);
        $marked = $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $admin['headers']);
        $this->assertSame(['Belt off', null], [$marked->json('outOfServiceReason'), $marked->json('outOfServiceInheritedFrom')], 'An own mark wins.');
        $this->assertSame('Belt off', $this->check($this->badgeOf($holder), $atTool['key'])->json('line2'));

        $this->assertNotContains($room, $this->ids($this->callOperation('GET', '/api/v1/areas?inService=true&parentId='.$shop, headers: $admin['headers'])));
        $this->assertContains($room, $this->ids($this->callOperation('GET', '/api/v1/areas?inService=false&parentId='.$shop, headers: $admin['headers'])));
        $this->assertContains($toolId, $this->ids($this->callOperation('GET', '/api/v1/tools?inService=false&areaId='.$site, headers: $admin['headers'])));
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$room.'/returnToService', headers: $admin['headers'])->assertStatus(200)->assertJsonPath('inService', false);
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/returnToService', headers: $admin['headers'])->assertStatus(200)->assertJsonPath('outOfServiceReason', 'Dust collector off');
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$shop.'/returnToService', headers: $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/areas/'.$site.'/returnToService', headers: $admin['headers'])->assertStatus(200);
        $this->assertTrue($this->check($this->badgeOf($holder), $atRoom['key'])->json('allowed'));
        $this->assertContains($room, $this->ids($this->callOperation('GET', '/api/v1/areas?inService=true&parentId='.$shop, headers: $admin['headers'])));
        $this->assertContains($toolId, $this->ids($this->callOperation('GET', '/api/v1/tools?inService=true&areaId='.$site, headers: $admin['headers'])));
    }

    public function test_the_access_record_keeps_the_location_of_each_check_and_a_move_changes_no_old_row(): void
    {
        $admin = $this->manager();
        $toolId = $this->tool($admin['headers']);
        $areaId = $this->area($admin['headers']);
        $reader = $this->reader($admin['headers']);
        $holder = $this->member();
        $this->locate($admin['headers'], $reader['id'], 'tool', $toolId)->assertStatus(200);
        $this->check($this->badgeOf($holder), $reader['key'])->assertStatus(200);
        $atTool = $this->newestRecord();
        $this->locate($admin['headers'], $reader['id'], 'area', $areaId)->assertStatus(200);
        $this->check($this->badgeOf($holder), $reader['key'])->assertStatus(200);
        $atArea = $this->newestRecord();

        $tool = $this->stored(Tool::class)->where('public_id', $toolId)->firstOrFail();
        $area = $this->stored(Area::class)->where('public_id', $areaId)->firstOrFail();
        $this->assertSame([$tool->id, null], [$atTool->tool_id, $atTool->area_id]);
        $this->assertSame([null, $area->id], [$atArea->tool_id, $atArea->area_id]);
        $this->assertSame([$tool->id, null], [$atTool->fresh()?->tool_id, $atTool->fresh()?->area_id], 'The earlier row still names the tool.');
    }

    public function test_a_merge_moves_who_marked_a_tool_to_the_person_kept(): void
    {
        $merged = $this->manager();
        $toolId = $this->tool($merged['headers']);
        $this->callOperationFromRead('POST', '/api/v1/tools/'.$toolId.'/takeOutOfService', ['reason' => 'Belt off'], $merged['headers'])->assertStatus(200);
        $kept = $this->app->make(PersonFixture::class)->person();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged['person'], $merged['person']));

        $this->assertSame($kept->id, $this->stored(Tool::class)->where('public_id', $toolId)->firstOrFail()->out_of_service_by_person_id);
    }

    /**
     * A new member in good standing, current in the agreement.
     */
    private function member(): Person
    {
        $person = $this->app->make(PersonFixture::class)->person();
        $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $person);
        $this->app->make(SignedAgreementFixture::class)->current($person);

        return $person;
    }

    /**
     * A new code of a person's badge, as their phone shows it now.
     *
     * @param  Person  $person  Whose it is.
     */
    private function badgeOf(Person $person): string
    {
        $this->badges ??= $this->app->make(BadgeCodes::class);

        return $this->badges->codeOf($person);
    }

    /**
     * Check a code with start, as a reader does.
     *
     * @param  string  $code  The code.
     * @param  string  $key  The reader's key.
     * @return TestResponse<Response>
     */
    private function check(string $code, string $key): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $code, 'action' => 'start'], $this->withKey($key))->assertStatus(200);
    }

    /**
     * The newest access record.
     */
    private function newestRecord(): AccessRecord
    {
        return $this->stored(AccessRecord::class)->orderByDesc('id')->firstOrFail();
    }
}
