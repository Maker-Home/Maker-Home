<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Contracts\People\PersonAges;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Places\SetAgeLinesRequest;
use App\Models\Areas\AreaAgeLine;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\ToolAgeLine;
use App\Services\Access\AgeLineTables;
use App\Services\Audit\MigrationWindow;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\ReauthenticationService;
use App\Support\ActedBy;
use App\Support\People\PeopleSettings;
use App\Support\SettingDeclarations;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\StaticSettings;

/**
 * The age lines of tools and areas (docs/design.md AGE-2, AGE-4, PRM-9, PRM-13, SEC-59), the clock
 * stopped: a tool's lines and an area's are set whole behind a recent reauthentication by whoever may
 * manage it, a steward for their own area and everything inside it, and a key whose permissions allow it;
 * a band left out reads alone; an age that starts no band, a band given twice, more than twenty lines and
 * an unknown line are refused; a retired tool or area takes none. The read gives every band as the bands
 * are set now, with the line in force, the strictest of the place's own and of each area above it, the
 * nearest of two equal ones, in the same statements however deep; the lists give none. Each change is in
 * the audit trail with its actor, and while the migration is pending every band reads alone. The lines are set
 * from the place's tag (API-26): from one another save moved past they are refused, a line in force moved by an
 * area above leaves the tag, and so does a change of what the caller is not shown, whose value the save keeps.
 */
final class AgeLinesTest extends AreasTestCase
{
    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->settings->set(PeopleSettings::AGE_BANDS, [0, 16, 18]);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->app->forgetInstance(PersonAges::class);
    }

    /**
     * Call an operation, forgetting this test's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(SetAgeLinesRequest::class);

        return $response;
    }

    public function test_a_system_admin_sets_the_lines_whole_behind_a_recent_reauthentication_and_fewer_lines_remove_the_others(): void
    {
        $admin = $this->systemAdmin();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $lines = [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']];

        foreach (['tools/'.$tool, 'areas/'.$area] as $path) {
            $this->reauthentications->given = false;
            $this->setLines($admin['headers'], $path, $lines)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
            $this->reauthentications->given = true;
            $set = $this->setLines($admin['headers'], $path, $lines)->assertStatus(200);
            $this->assertSame(['notAtAll', 'withGuardian', 'alone'], array_column((array) $set->json('ageLines'), 'line'), $path);
            $this->assertSame($set->json('ageLines'), $this->callOperation('GET', '/api/v1/'.$path, headers: $admin['headers'])->assertStatus(200)->json('ageLines'), 'The write answers as the read does.');
        }
        $this->assertSame([0, 16], $this->ownAges(ToolAgeLine::class, 'tool_id', $tool));
        $this->assertSame([0, 16], $this->ownAges(AreaAgeLine::class, 'area_id', $area));

        foreach (['tools/'.$tool, 'areas/'.$area] as $path) {
            $this->setLines($admin['headers'], $path, [['fromAge' => 16, 'line' => 'notAtAll']])->assertStatus(200)->assertJsonPath('ageLines.0.line', 'alone')->assertJsonPath('ageLines.1.line', 'notAtAll');
        }
        $this->assertSame([16], $this->ownAges(ToolAgeLine::class, 'tool_id', $tool), 'A band left out has its line removed.');
        $this->assertSame([16], $this->ownAges(AreaAgeLine::class, 'area_id', $area));
        $this->setLines($admin['headers'], 'tools/'.$tool, [])->assertStatus(200);
        $this->assertSame([], $this->ownAges(ToolAgeLine::class, 'tool_id', $tool));
    }

    public function test_each_change_of_a_line_is_in_the_audit_trail_with_its_actor_and_nothing_is_written_where_nothing_changed(): void
    {
        $admin = $this->systemAdmin();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $entries = static fn (string $type, string $action): int => DB::table('audit_entries')->where('record_type', $type)->where('actor_person_id', $admin['personId'])->where('action', $action)->count();

        $this->setLines($admin['headers'], 'tools/'.$tool, [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']])->assertStatus(200);
        $this->setLines($admin['headers'], 'areas/'.$area, [['fromAge' => 0, 'line' => 'withGuardian']])->assertStatus(200);
        $this->assertSame([2, 1], [$entries('toolAgeLine', 'created'), $entries('areaAgeLine', 'created')]);
        $this->assertSame(2, DB::table('audit_entries')->where('record_type', 'toolAgeLine')->where('operation_id', 'setToolAgeLines')->where('actor_person_id', $admin['personId'])->count());

        $this->setLines($admin['headers'], 'tools/'.$tool, [['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 0, 'line' => 'notAtAll']])->assertStatus(200);
        $this->assertSame([2, 0, 0], [$entries('toolAgeLine', 'created'), $entries('toolAgeLine', 'updated'), $entries('toolAgeLine', 'deleted')], 'The same lines write nothing.');

        $this->setLines($admin['headers'], 'tools/'.$tool, [['fromAge' => 16, 'line' => 'notAtAll']])->assertStatus(200);
        $this->assertSame([1, 1], [$entries('toolAgeLine', 'updated'), $entries('toolAgeLine', 'deleted')]);
    }

    public function test_a_steward_sets_the_lines_of_their_area_an_area_inside_it_and_a_tool_in_it_and_never_another_areas(): void
    {
        $admin = $this->manager();
        [$building, $own] = $this->chain($admin['headers'], 2);
        $inside = $this->area($admin['headers'], $own);
        $tool = $this->tool($admin['headers'], $inside);
        $sibling = $this->area($admin['headers'], $building);
        $siblingTool = $this->tool($admin['headers'], $sibling);
        $steward = $this->steward($own);
        $lines = [['fromAge' => 0, 'line' => 'notAtAll']];

        foreach (['areas/'.$own, 'areas/'.$inside, 'tools/'.$tool] as $path) {
            $this->setLines($steward['headers'], $path, $lines)->assertStatus(200)->assertJsonPath('ageLines.0.line', 'notAtAll');
        }
        $nobody = $this->setLines($steward['headers'], 'areas/'.$this->ids->next()->value, $lines)->assertStatus(404)->json('error');
        foreach (['areas/'.$sibling, 'areas/'.$building, 'tools/'.$siblingTool] as $path) {
            $this->assertSame($nobody, $this->setLines($steward['headers'], $path, $lines)->assertStatus(404)->json('error'), $path.' is answered as none.');
        }
        $this->assertSame([], $this->ownAges(AreaAgeLine::class, 'area_id', $sibling));
        $this->assertSame([], $this->ownAges(ToolAgeLine::class, 'tool_id', $siblingTool));
    }

    public function test_a_person_without_the_permission_is_refused(): void
    {
        $admin = $this->manager();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $viewer = $this->admin([CatalogueArea::Access->value => Level::View]);

        $this->setLines($viewer['headers'], 'tools/'.$tool, [])->assertStatus(403)->assertJsonPath('error.permission', 'access.tool.manage');
        $this->setLines($viewer['headers'], 'areas/'.$area, [])->assertStatus(403)->assertJsonPath('error.permission', 'access.area.manage');
    }

    public function test_a_key_with_the_permission_sets_the_lines_and_one_without_is_refused(): void
    {
        $admin = $this->admin([CatalogueArea::System->value => Level::Manage, CatalogueArea::Access->value => Level::Manage]);
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $with = $this->withKey($this->makeKey($admin['headers'], ['access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.create', 'access.area.delete', 'access.area.edit'])['key']);
        $without = $this->withKey($this->makeKey($admin['headers'], ['access.tool.view', 'access.area.view'])['key']);
        // The real records of reauthentications, by which a key alone stands for one.
        $this->app->instance(ReauthenticationVerifier::class, $this->app->make(ReauthenticationService::class));

        foreach (['tools/'.$tool, 'areas/'.$area] as $path) {
            $this->setLines($with, $path, [['fromAge' => 16, 'line' => 'withGuardian']])->assertStatus(200)->assertJsonPath('ageLines.1.line', 'withGuardian');
            $this->setLines($without, $path, [])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertSame([16], $this->ownAges(ToolAgeLine::class, 'tool_id', $tool));
    }

    public function test_a_key_that_may_set_the_lines_and_not_read_the_place_is_asked_no_tag_and_one_that_may_read_it_is(): void
    {
        $admin = $this->admin([CatalogueArea::System->value => Level::Manage, CatalogueArea::Access->value => Level::Manage]);
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $blind = $this->withKey($this->makeKey($admin['headers'], ['access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.create', 'access.area.delete', 'access.area.edit'])['key']);
        $reader = $this->withKey($this->makeKey($admin['headers'], ['access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.tool.view', 'access.area.view'])['key']);
        $this->app->instance(ReauthenticationVerifier::class, $this->app->make(ReauthenticationService::class));
        $otherTag = (string) $this->withTagOf('/api/v1/areas/'.$this->area($admin['headers']), $admin['headers'])['If-Match'];

        foreach (['tools/'.$tool, 'areas/'.$area] as $path) {
            $read = $this->withTagOf('/api/v1/'.$path, $reader);
            $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => [['fromAge' => 16, 'line' => 'withGuardian']]], $blind)->assertStatus(200);
            foreach ([$otherTag, '*'] as $wrong) {
                $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => [['fromAge' => 0, 'line' => 'notAtAll']]], [...$blind, 'If-Match' => $wrong])->assertStatus(200);
            }
            $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => []], $reader)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
            $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => []], $read)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
            $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => []], [...$reader, 'If-Match' => '*'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }
        $this->assertSame([0], $this->ownAges(ToolAgeLine::class, 'tool_id', $tool), 'The reader set nothing.');
    }

    public function test_lines_set_from_a_tag_another_save_moved_past_are_refused_and_from_the_answers_tag_set_again(): void
    {
        $admin = $this->manager();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);

        foreach (['tools/'.$tool, 'areas/'.$area] as $path) {
            $read = $this->withTagOf('/api/v1/'.$path, $admin['headers']);
            $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => []], $admin['headers'])->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
            $set = $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => [['fromAge' => 16, 'line' => 'withGuardian']]], $read)->assertStatus(200);
            $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => [['fromAge' => 0, 'line' => 'notAtAll']]], $read)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
            $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => [['fromAge' => 0, 'line' => 'notAtAll']]], [...$admin['headers'], 'If-Match' => (string) $set->json('etag')])->assertStatus(200);
        }
        $this->assertSame([0], $this->ownAges(ToolAgeLine::class, 'tool_id', $tool), 'The stale lines were never set.');
    }

    public function test_a_line_in_force_moved_by_an_area_above_leaves_the_tools_tag_and_its_save_stands(): void
    {
        $admin = $this->manager();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $read = $this->withTagOf('/api/v1/tools/'.$tool, $admin['headers']);

        $this->setLines($admin['headers'], 'areas/'.$area, [['fromAge' => 0, 'line' => 'notAtAll']])->assertStatus(200);

        $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->assertJsonPath('ageLines.0.lineInForce', 'notAtAll')->assertHeader('ETag', $read['If-Match']);
        $this->callOperation('PUT', '/api/v1/tools/'.$tool.'/ageLines', ['ageLines' => [['fromAge' => 16, 'line' => 'withGuardian']]], $read)->assertStatus(200)->assertJsonPath('ageLines.0.lineInForce', 'notAtAll');
    }

    public function test_a_change_of_what_a_caller_is_not_shown_leaves_their_tag_and_their_save_keeps_it(): void
    {
        $admin = $this->admin([CatalogueArea::System->value => Level::Manage, CatalogueArea::Access->value => Level::Manage]);
        $tool = $this->tool($admin['headers'], $this->area($admin['headers']));
        $piece = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $piece['id'], 'tool', $tool)->assertStatus(200);
        // A key that manages tools and sees no hardware.
        $key = $this->withKey($this->makeKey($admin['headers'], ['access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.tool.view'])['key']);
        $this->app->instance(ReauthenticationVerifier::class, $this->app->make(ReauthenticationService::class));
        $keyRead = $this->withTagOf('/api/v1/tools/'.$tool, $key);
        $adminRead = $this->withTagOf('/api/v1/tools/'.$tool, $admin['headers']);

        $this->callOperationFromRead('PATCH', '/api/v1/hardware/'.$piece['id'], ['name' => 'Renamed reader'], $admin['headers'])->assertStatus(200);

        $this->assertArrayNotHasKey('hardware', (array) $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $key)->json());
        $this->assertSame($keyRead['If-Match'], $this->withTagOf('/api/v1/tools/'.$tool, $key)['If-Match'], 'The key is shown nothing that changed.');
        $this->assertNotSame($adminRead['If-Match'], $this->withTagOf('/api/v1/tools/'.$tool, $admin['headers'])['If-Match'], 'The admin is shown the hardware.');
        $this->callOperation('PUT', '/api/v1/tools/'.$tool.'/ageLines', ['ageLines' => [['fromAge' => 16, 'line' => 'withGuardian']]], $keyRead)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->assertJsonPath('hardware.0.name', 'Renamed reader');
    }

    public function test_a_retired_tool_and_a_retired_area_answer_not_found(): void
    {
        $admin = $this->manager();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$tool, headers: $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$area, headers: $admin['headers'])->assertStatus(200);

        $this->setLines($admin['headers'], 'tools/'.$tool, [['fromAge' => 0, 'line' => 'notAtAll']])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->setLines($admin['headers'], 'areas/'.$area, [['fromAge' => 0, 'line' => 'notAtAll']])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame([], $this->ownAges(ToolAgeLine::class, 'tool_id', $tool));
    }

    public function test_an_unknown_band_a_band_given_twice_twenty_one_lines_and_an_unknown_line_are_refused_naming_the_field(): void
    {
        $admin = $this->manager();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $many = array_fill(0, 21, ['fromAge' => 0, 'line' => 'alone']);

        foreach (['tools/'.$tool, 'areas/'.$area] as $path) {
            $this->setLines($admin['headers'], $path, [['fromAge' => 0, 'line' => 'alone'], ['fromAge' => 12, 'line' => 'notAtAll']])->assertStatus(422)->assertJsonPath('error.code', 'ageBandUnknown')->assertJsonStructure(['error' => ['fields' => ['ageLines.1.fromAge']]]);
            $this->setLines($admin['headers'], $path, [['fromAge' => 16, 'line' => 'alone'], ['fromAge' => 16, 'line' => 'notAtAll']])->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['ageLines.1.fromAge']]]);
            $this->setLines($admin['headers'], $path, $many)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['ageLines']]]);
            $this->setLines($admin['headers'], $path, [['fromAge' => 0, 'line' => 'sometimes']])->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['ageLines.0.line']]]);
        }
        $this->assertSame([], $this->ownAges(ToolAgeLine::class, 'tool_id', $tool), 'Nothing refused is kept.');
        $this->assertSame([], $this->ownAges(AreaAgeLine::class, 'area_id', $area));
    }

    public function test_the_read_gives_every_band_one_with_no_line_reading_alone_and_the_lists_give_none(): void
    {
        $admin = $this->manager();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $this->setLines($admin['headers'], 'tools/'.$tool, [['fromAge' => 16, 'line' => 'withGuardian']])->assertStatus(200);

        $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('ageLines', [
            ['fromAge' => 0, 'untilAge' => 16, 'line' => 'alone', 'lineInForce' => 'alone', 'lineInForceFrom' => null],
            ['fromAge' => 16, 'untilAge' => 18, 'line' => 'withGuardian', 'lineInForce' => 'withGuardian', 'lineInForceFrom' => null],
            ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone', 'lineInForce' => 'alone', 'lineInForceFrom' => null],
        ]);
        $this->assertSame(['alone', 'alone', 'alone'], array_column((array) $this->callOperation('GET', '/api/v1/areas/'.$area, headers: $admin['headers'])->assertStatus(200)->json('ageLines'), 'line'));
        $this->assertArrayNotHasKey('ageLines', (array) $this->callOperation('GET', '/api/v1/tools?areaId='.$area, headers: $admin['headers'])->assertStatus(200)->json('items.0'));
        $this->assertArrayNotHasKey('ageLines', (array) $this->callOperation('GET', '/api/v1/areas', headers: $admin['headers'])->assertStatus(200)->json('items.0'));
    }

    public function test_the_line_in_force_is_the_strictest_of_the_place_and_each_area_above_it_the_nearest_of_two_equal_ones(): void
    {
        $admin = $this->manager();
        [$top, $middle, $low] = $this->chain($admin['headers'], 3);
        $tool = $this->tool($admin['headers'], $low);
        $this->setLines($admin['headers'], 'areas/'.$top, [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']])->assertStatus(200);
        $this->setLines($admin['headers'], 'areas/'.$middle, [['fromAge' => 18, 'line' => 'withGuardian']])->assertStatus(200);
        $this->setLines($admin['headers'], 'areas/'.$low, [['fromAge' => 16, 'line' => 'withGuardian']])->assertStatus(200);
        $this->setLines($admin['headers'], 'tools/'.$tool, [['fromAge' => 18, 'line' => 'notAtAll']])->assertStatus(200);

        $this->assertSame([
            ['alone', 'notAtAll', $top],
            ['alone', 'withGuardian', $low],
            ['notAtAll', 'notAtAll', null],
        ], self::inForce($this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->assertStatus(200)), 'From three levels up; the nearest of two equal; its own where it is the strictest.');
        $this->assertSame([
            ['alone', 'notAtAll', $top],
            ['withGuardian', 'withGuardian', null],
            ['alone', 'withGuardian', $middle],
        ], self::inForce($this->callOperation('GET', '/api/v1/areas/'.$low, headers: $admin['headers'])->assertStatus(200)), 'From two levels up; its own where an area above is as strict; from the area above.');
        $this->callOperation('GET', '/api/v1/areas/'.$low, headers: $admin['headers'])->assertJsonPath('ageLines.0.lineInForceFrom.name', $this->callOperation('GET', '/api/v1/areas/'.$top, headers: $admin['headers'])->json('name'));
    }

    public function test_a_band_added_to_the_settings_since_reads_alone(): void
    {
        $admin = $this->manager();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $this->setLines($admin['headers'], 'areas/'.$area, [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']])->assertStatus(200);

        $this->settings->set(PeopleSettings::AGE_BANDS, [0, 12, 16, 18]);

        $this->assertSame([
            ['alone', 'notAtAll', $area],
            ['alone', 'alone', null],
            ['alone', 'withGuardian', $area],
            ['alone', 'alone', null],
        ], self::inForce($this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->assertStatus(200)));
        $this->assertSame([0, 12, 16, 18], array_column((array) $this->callOperation('GET', '/api/v1/areas/'.$area, headers: $admin['headers'])->json('ageLines'), 'fromAge'));
    }

    public function test_the_reads_cost_the_same_statements_at_one_level_as_at_four(): void
    {
        $admin = $this->manager();
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (preg_match('/age_lines|"(tools|areas)"|FROM areas/', $query->sql) === 1) {
                $statements++;
            }
        });
        $counts = [];
        foreach ([1, 4] as $levels) {
            $chain = $this->chain($admin['headers'], $levels);
            $deepest = $chain[$levels - 1];
            $tool = $this->tool($admin['headers'], $deepest);
            foreach ($chain as $areaId) {
                $this->setLines($admin['headers'], 'areas/'.$areaId, [['fromAge' => 16, 'line' => 'withGuardian']])->assertStatus(200);
            }
            $this->setLines($admin['headers'], 'tools/'.$tool, [['fromAge' => 0, 'line' => 'notAtAll']])->assertStatus(200);
            foreach (['/api/v1/tools/'.$tool, '/api/v1/areas/'.$deepest] as $index => $read) {
                $before = $statements;
                $this->callOperation('GET', $read, headers: $admin['headers'])->assertStatus(200)->assertJsonPath('ageLines.1.lineInForce', 'withGuardian');
                $counts[$index][$levels] = $statements - $before;
            }
        }

        foreach ($counts as $index => $byLevels) {
            $this->assertSame($byLevels[1], $byLevels[4], 'Read '.$index.' costs no more four levels down.');
        }
    }

    public function test_while_the_migration_is_pending_every_band_reads_alone_and_no_line_is_set(): void
    {
        $admin = $this->manager();
        $area = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $area);
        $this->setLines($admin['headers'], 'areas/'.$area, [['fromAge' => 0, 'line' => 'notAtAll']])->assertStatus(200);
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE tool_age_lines');
                DB::statement('DROP TABLE area_age_lines');
            });
            $this->app->instance(AgeLineTables::class, new AgeLineTables($this->app->make(ConnectionResolverInterface::class)));
            // The reads made for the lines' tags above kept their controllers, so each is made again here too.
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }

            foreach (['tools/'.$tool, 'areas/'.$area] as $path) {
                $this->assertSame(['alone', 'alone', 'alone'], array_column((array) $this->callOperation('GET', '/api/v1/'.$path, headers: $admin['headers'])->assertStatus(200)->json('ageLines'), 'lineInForce'), $path);
            }
            $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$tool, ['name' => 'Renamed '.$tool], $admin['headers'])->assertStatus(200);
            // A route keeps the controller it made, so each is made again and asks the tables afresh, as a new process would.
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
            foreach (['tools/'.$tool, 'areas/'.$area] as $path) {
                $this->assertSame('unavailable', $this->setLines($admin['headers'], $path, [['fromAge' => 0, 'line' => 'alone']])->assertStatus(503)->json('error.code'), $path);
            }
            $this->assertFalse(Schema::hasTable('area_age_lines'));
        } finally {
            DB::rollBack();
            $this->app->instance(AgeLineTables::class, new AgeLineTables($this->app->make(ConnectionResolverInterface::class)));
        }
    }

    /**
     * A person signed in who holds the starting role that carries global admin.
     *
     * @return array{personId: string, headers: array<string, string>}
     */
    private function systemAdmin(): array
    {
        $signedIn = $this->callers->admin();
        $role = $this->app->make(RoleService::class)->firstCarrying(Permission::SystemGlobalAdmin);
        $this->assertInstanceOf(Role::class, $role);
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system()));

        return ['personId' => $signedIn['person']->public_id, 'headers' => $signedIn['headers']];
    }

    /**
     * Set a tool's or an area's lines through the operation.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $path  `tools/<id>` or `areas/<id>`.
     * @param  list<array{fromAge: int, line: string}>  $lines  The lines.
     * @return TestResponse<Response>
     */
    private function setLines(array $as, string $path, array $lines): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => $lines], $this->withTagOf('/api/v1/'.$path, $as));
    }

    /**
     * The ages of the bands a place has a line of its own for, as stored.
     *
     * @param  class-string<ToolAgeLine|AreaAgeLine>  $model  The lines' model.
     * @param  string  $column  The column that names the place.
     * @param  string  $placeId  The place's id.
     * @return list<int>
     */
    private function ownAges(string $model, string $column, string $placeId): array
    {
        $places = $column === 'tool_id' ? 'tools' : 'areas';
        $key = DB::table($places)->where('public_id', $placeId)->value('id');

        return array_values(array_map(intval(...), $this->stored($model)->where($column, $key)->orderBy('from_age')->pluck('from_age')->all()));
    }

    /**
     * Each band's own line, the line in force and the id of the area it comes from, of a read.
     *
     * @param  TestResponse<Response>  $read  The read.
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    private static function inForce(TestResponse $read): array
    {
        return array_values(array_map(
            static fn (array $line): array => [(string) $line['line'], (string) $line['lineInForce'], isset($line['lineInForceFrom']) ? (string) $line['lineInForceFrom']['id'] : null],
            (array) $read->json('ageLines'),
        ));
    }
}
