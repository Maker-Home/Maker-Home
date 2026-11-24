<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Database\Fixtures\FrontendFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Retiring an area that has something inside it (docs/design.md ACC-29, HW-5): with the area that takes
 * what is inside, its areas, its tools and the hardware located at it move there in the same act, each
 * audited as a move made by hand, the hardware's key untouched, the retired ones left where they are,
 * and the area retired; without one it is refused as still in use. An area to take them that is not
 * found, retired, the area itself, inside it, or outside a steward's reach is refused as not found alike,
 * and a move the tree does not allow, or one that would put a ninth piece at one place, moves nothing
 * and retires nothing. A repeat answers the retired area and moves nothing. An integration key does all
 * of it as its permissions allow. The list of areas, asked for those the caller may manage, gives those
 * alone, which the dialog offers to take what is inside: a role limited to chosen areas is given those,
 * by a session, a personal token or a token beside a key alike, and a key that manages every area every one.
 */
final class RetireAreaMovesTest extends AreasTestCase
{
    public function test_the_areas_tools_and_hardware_inside_move_to_the_area_named_and_the_area_is_retired_in_one_act(): void
    {
        $admin = $this->manager();
        $target = $this->area($admin['headers']);
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $bench = $this->area($admin['headers'], $room);
        $oldRoom = $this->area($admin['headers'], $shop);
        $tool = $this->tool($admin['headers'], $shop);
        $oldTool = $this->tool($admin['headers'], $shop);
        $reader = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$oldRoom, headers: $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$oldTool, headers: $admin['headers'])->assertStatus(200);
        $keyBefore = $this->stored(IntegrationKey::class)->whereNull('revoked_at')->where('hardware_id', $this->stored(Hardware::class)->where('public_id', $reader['id'])->value('id'))->firstOrFail();

        $retired = $this->retire($admin['headers'], $shop, $target)->assertStatus(200);
        $this->assertAnswersAsDeclared($retired);
        $this->assertNotNull($retired->json('retiredAt'));
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('parent.id'));
        $this->assertSame($room, $this->callOperation('GET', '/api/v1/areas/'.$bench, headers: $admin['headers'])->json('parent.id'), 'An area moves with what is inside it.');
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'));
        $this->assertSame(['area', $target], [$this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->json('location.type'), $this->current($reader['key'])->json('hardware.location.id')]);
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/areas/'.$oldRoom, headers: $admin['headers'])->json('parent.id'), 'A retired area inside stays.');
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/tools/'.$oldTool, headers: $admin['headers'])->json('area.id'), 'A retired tool stays.');
        $keyAfter = $keyBefore->fresh();
        $this->assertNotNull($keyAfter);
        $this->assertSame([null, $keyBefore->secret_hash], [$keyAfter->revoked_at, $keyAfter->secret_hash], 'The reader keeps its key.');
        $this->current($reader['key'])->assertStatus(200);
        $this->assertSame([0, 0, 0], $this->inUseInside($shop), 'Nothing in use is left at the retired area.');
        foreach ([$room, $tool, $reader['id']] as $moved) {
            $this->assertSame(1, $this->entriesOf($moved), 'Each move is audited as the retiring\'s.');
        }
        $this->assertSame(0, $this->entriesOf($bench), 'An area inside one that moved is not touched.');
    }

    public function test_without_an_area_to_take_it_something_inside_is_still_in_use_and_an_empty_area_takes_one_and_moves_nothing(): void
    {
        $admin = $this->manager();
        $target = $this->area($admin['headers']);
        $shop = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $shop);

        $refused = $this->retire($admin['headers'], $shop)->assertStatus(422)->assertJsonPath('error.code', 'stillInUse');
        $this->assertSame('Something still uses this area. Choose the area that takes it, and delete it again.', $refused->json('error.message'));
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'));
        $empty = $this->area($admin['headers']);
        $this->assertNotNull($this->retire($admin['headers'], $empty, $target)->assertStatus(200)->json('retiredAt'));
    }

    public function test_an_area_to_take_it_not_found_retired_itself_or_inside_it_is_refused_and_nothing_moves(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $bench = $this->area($admin['headers'], $room);
        $tool = $this->tool($admin['headers'], $shop);
        $retired = $this->area($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$retired, headers: $admin['headers'])->assertStatus(200);

        foreach (['none' => $this->ids->next()->value, 'retired' => $retired, 'itself' => $shop, 'inside' => $room, 'inside that' => $bench] as $case => $moveTo) {
            $refused = $this->retire($admin['headers'], $shop, $moveTo)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
            $this->assertAnswersAsDeclared($refused);
            $this->assertArrayHasKey('moveTo', (array) $refused->json('error.fields'), $case);
        }
        $this->retire($admin['headers'], $shop, 'not an id')->assertStatus(400);
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('parent.id'));
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'));
        $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
    }

    public function test_a_move_the_tree_does_not_allow_or_a_ninth_piece_at_one_place_moves_nothing_and_retires_nothing(): void
    {
        $admin = $this->manager();
        $three = $this->chain($admin['headers'], 3);
        $shop = $this->area($admin['headers']);
        $first = $this->area($admin['headers'], $shop);
        $deep = $this->area($admin['headers'], $shop);
        $this->area($admin['headers'], $deep);
        $tool = $this->tool($admin['headers'], $shop);

        $refused = $this->retire($admin['headers'], $shop, $three[2])->assertStatus(422)->assertJsonPath('error.code', 'parentNotAllowed');
        $this->assertAnswersAsDeclared($refused);
        $this->assertArrayHasKey('moveTo', (array) $refused->json('error.fields'));
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/areas/'.$first, headers: $admin['headers'])->json('parent.id'), 'The area moved before the refusal is moved back.');
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'));
        $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
        $this->assertSame(0, $this->entriesOf($first), 'Nothing of a refused retiring is audited.');

        $full = $this->area($admin['headers']);
        for ($piece = 0; $piece < 8; $piece++) {
            $this->locate($admin['headers'], $this->addReader($admin['headers'])['id'], 'area', $full)->assertStatus(200);
        }
        $room = $this->area($admin['headers']);
        $inside = $this->area($admin['headers'], $room);
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $room)->assertStatus(200);
        $this->assertAnswersAsDeclared($this->retire($admin['headers'], $room, $full)->assertStatus(422)->assertJsonPath('error.code', 'locationFull'));
        $this->assertSame($room, $this->callOperation('GET', '/api/v1/areas/'.$inside, headers: $admin['headers'])->json('parent.id'));
        $this->assertSame($room, $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->json('location.id'));
        $this->assertNull($this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('retiredAt'));
    }

    public function test_a_steward_moves_things_only_to_an_area_within_their_reach_and_one_outside_is_answered_as_none(): void
    {
        $admin = $this->manager();
        [$building, $own] = $this->chain($admin['headers'], 2);
        $shop = $this->area($admin['headers'], $own);
        $target = $this->area($admin['headers'], $own);
        $outside = $this->area($admin['headers'], $building);
        $tool = $this->tool($admin['headers'], $shop);
        $steward = $this->steward($own);
        $shopSteward = $this->steward($shop);

        $nobody = $this->retire($steward['headers'], $shop, $this->ids->next()->value)->assertStatus(422)->json('error');
        $this->assertSame($nobody, $this->retire($steward['headers'], $shop, $outside)->assertStatus(422)->json('error'), 'An area outside the steward\'s reach is answered as none.');
        $this->assertSame($nobody, $this->retire($steward['headers'], $shop, $building)->assertStatus(422)->json('error'));
        $this->retire($shopSteward['headers'], $shop, $target)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'));
        $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $shopSteward['headers'])->assertStatus(200);

        $this->retire($steward['headers'], $shop, $target)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $steward['headers'])->assertStatus(200)->assertJsonPath('area.id', $target);
        $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $shopSteward['headers'])->assertStatus(404);
    }

    public function test_a_repeat_answers_the_retired_area_and_moves_nothing_and_a_viewer_retires_nothing(): void
    {
        $admin = $this->manager();
        $viewer = $this->admin([Area::Access->value => Level::View]);
        $target = $this->area($admin['headers']);
        $other = $this->area($admin['headers']);
        $shop = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $shop);

        $this->retire($viewer['headers'], $shop, $target)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($shop, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'));
        $first = $this->retire($admin['headers'], $shop, $target)->assertStatus(200);
        $this->travel(5)->seconds();
        $this->assertSame($first->json('retiredAt'), $this->retire($admin['headers'], $shop, $target)->assertStatus(200)->json('retiredAt'));
        $this->assertSame($first->json('retiredAt'), $this->retire($admin['headers'], $shop, $other)->assertStatus(200)->json('retiredAt'));
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'));
        $this->assertSame(1, $this->entriesOf($tool), 'The repeat writes nothing.');
    }

    public function test_an_integration_key_retires_and_moves_as_its_permissions_allow(): void
    {
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => ['access.area.create', 'access.area.delete', 'access.area.edit', 'access.area.view'],
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $maker['headers'])->assertStatus(201);
        $key = $this->withKey((string) $made->json('key'));
        $target = $this->area($maker['headers']);
        $shop = $this->area($maker['headers']);
        $room = $this->area($maker['headers'], $shop);

        $this->retire($key, $shop, $target)->assertStatus(200);
        $this->assertSame($target, $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $maker['headers'])->json('parent.id'));
    }

    public function test_the_list_asked_for_the_areas_the_caller_may_manage_gives_those_alone(): void
    {
        $admin = $this->manager();
        [$building, $own] = $this->chain($admin['headers'], 2);
        $inside = $this->area($admin['headers'], $own);
        $outside = $this->area($admin['headers'], $building);
        $steward = $this->steward($own);
        $person = $this->stored(Person::class)->where('public_id', $steward['personId'])->firstOrFail();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Viewer '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));

        $seen = $this->ids($this->callOperation('GET', '/api/v1/areas?limit=200', headers: $steward['headers']));
        $managed = $this->ids($this->callOperation('GET', '/api/v1/areas?manageable=true&limit=200', headers: $steward['headers']));

        $this->assertContains($outside, $seen);
        $this->assertEqualsCanonicalizing([$own, $inside], array_values(array_intersect($managed, [$building, $own, $inside, $outside])));
        $this->assertContains($outside, $this->ids($this->callOperation('GET', '/api/v1/areas?manageable=true&limit=200', headers: $admin['headers'])), 'A caller who manages every area is given every one.');
    }

    public function test_a_role_limited_to_two_chosen_areas_is_given_those_two_by_session_personal_token_and_beside_a_key_and_an_unlimited_key_every_one(): void
    {
        $admin = $this->manager();
        $first = $this->area($admin['headers']);
        $second = $this->area($admin['headers']);
        $outside = $this->area($admin['headers']);
        $signedIn = $this->callers->admin();
        $levels = [];
        $viewing = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Access ? Level::Manage : Level::None;
            $viewing[$area->value] = $area === Area::Access ? Level::View : Level::None;
        }
        $roles = $this->app->make(RoleService::class);
        $grants = $this->app->make(RoleGrantService::class);
        $steward = $roles->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        foreach ([$first, $second] as $chosen) {
            $this->assertInstanceOf(RoleGrant::class, $grants->give($signedIn['person'], $steward, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $chosen)));
        }
        $viewer = $roles->create(new RoleDefinition('Viewer '.$this->ids->next()->value, new AreaLevels($viewing), []));
        $this->assertInstanceOf(RoleGrant::class, $grants->give($signedIn['person'], $viewer, null, ActedBy::system()));
        $token = $this->callers->withPersonalToken($signedIn['person'])['headers'];
        $frontend = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($frontend->clientId, $frontend->clientSecret, $frontend->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => ['access.area.create', 'access.area.delete', 'access.area.edit', 'access.area.view'],
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage])['headers'])->assertStatus(201);
        $ours = [$first, $second, $outside];

        foreach (['session' => $signedIn['headers'], 'personal token' => $token, 'beside the frontend\'s key' => [...$signedIn['headers'], 'MH-Integration-Key' => $frontend->frontendKey]] as $by => $headers) {
            $this->assertContains($outside, $this->ids($this->callOperation('GET', '/api/v1/areas?limit=200', headers: $headers)), $by);
            $managed = $this->ids($this->callOperation('GET', '/api/v1/areas?manageable=true&limit=200', headers: $headers));
            $this->assertEqualsCanonicalizing([$first, $second], array_values(array_intersect($managed, $ours)), $by);
        }
        $byKey = $this->ids($this->callOperation('GET', '/api/v1/areas?manageable=true&limit=200', headers: $this->withKey((string) $made->json('key'))));
        $this->assertEqualsCanonicalizing($ours, array_values(array_intersect($byKey, $ours)), 'A key that manages every area is given every one.');
    }

    /**
     * Retire an area through the operation.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $areaId  The area.
     * @param  ?string  $moveTo  The area that takes what is inside; null for none.
     * @return TestResponse<Response>
     */
    private function retire(array $as, string $areaId, ?string $moveTo = null): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$areaId.($moveTo === null ? '' : '?moveTo='.rawurlencode($moveTo)), headers: $as);
    }

    /**
     * How many audit entries the retiring wrote of one record's change.
     *
     * @param  string  $publicId  The record's id.
     */
    private function entriesOf(string $publicId): int
    {
        return DB::table('audit_entries')->where('record_public_id', $publicId)->where('action', 'updated')->where('operation_id', 'retireArea')->count();
    }

    /**
     * How many areas, tools and pieces of hardware that are not retired are still inside an area.
     *
     * @param  string  $areaId  The area's id.
     * @return list<int>
     */
    private function inUseInside(string $areaId): array
    {
        $key = $this->stored(AreaRecord::class)->where('public_id', $areaId)->value('id');

        return [
            $this->stored(AreaRecord::class)->where('parent_id', $key)->whereNull('retired_at')->count(),
            $this->stored(Tool::class)->where('area_id', $key)->whereNull('retired_at')->count(),
            $this->stored(Hardware::class)->where('area_id', $key)->whereNull('retired_at')->count(),
        ];
    }
}
