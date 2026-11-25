<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\System\SystemTestCase;

/**
 * The operation changeSetting (docs/design.md OPS-16): a structured setting is changed in place, the
 * patch applied to the value as stored now, so a process holding an older copy cannot overwrite an edit
 * made since; a single value is refused as not structured.
 */
final class ChangeSettingTest extends SystemTestCase
{
    public function test_the_named_parts_change_a_part_set_to_null_is_removed_and_the_rest_is_kept(): void
    {
        [$setting, $as] = $this->structured(['a' => 1, 'b' => ['c' => 2, 'd' => 3]]);

        $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => ['b' => ['c' => 9], 'e' => 'new']], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))
            ->assertStatus(200)->assertJson(['isSet' => true, 'type' => 'structured', 'value' => ['a' => 1, 'b' => ['c' => 9, 'd' => 3], 'e' => 'new']]);
        $removed = $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => ['a' => null]], $this->withTagOf('/api/v1/settings/'.$setting->name, $as));

        $removed->assertStatus(200);
        $this->assertSame(['b' => ['c' => 9, 'd' => 3], 'e' => 'new'], ApiTestCase::withoutTags($removed->json('value')));
        $this->assertSame(2, DB::table('audit_entries')->where('record_type', 'setting')->where('operation_id', 'changeSetting')
            ->where('record_public_id', DB::table('settings')->where('name', $setting->name)->value('public_id'))->count());
    }

    public function test_an_object_keyed_by_numbers_and_an_empty_nested_object_are_changed_as_objects(): void
    {
        [$setting, $as] = $this->structured([]);
        $uri = '/api/v1/settings/'.$setting->name;
        $stored = static fn (): string => (string) DB::table('settings')->where('name', $setting->name)->value('value');

        $this->callOperation('PATCH', $uri, ['patch' => (object) ['0' => 5, '1' => 7]], $this->withTagOf($uri, $as))->assertStatus(200);
        $this->assertSame('{"0":5,"1":7}', $stored());
        $this->callOperation('PATCH', $uri, ['patch' => (object) ['0' => 6]], $this->withTagOf($uri, $as))->assertStatus(200);
        $this->assertSame('{"0":6,"1":7}', $stored());
        $this->callOperation('PATCH', $uri, ['patch' => ['outer' => (object) ['0' => (object) ['a' => 1]]]], $this->withTagOf($uri, $as))->assertStatus(200);
        $this->callOperation('PATCH', $uri, ['patch' => ['outer' => new \stdClass]], $this->withTagOf($uri, $as))->assertStatus(200);
        $this->callOperation('PATCH', $uri, ['patch' => ['outer' => (object) ['0' => (object) ['b' => 2]]]], $this->withTagOf($uri, $as))->assertStatus(200);

        $this->assertSame('{"0":6,"1":7,"outer":{"0":{"a":1,"b":2}}}', $stored());
    }

    public function test_a_process_holding_an_older_copy_cannot_overwrite_an_edit_made_since(): void
    {
        [$setting, $as] = $this->structured(['first' => 1]);
        $snapshot = $this->app->make(SettingsReader::class);
        $this->assertSame(['first' => 1], ApiTestCase::withoutTags($snapshot->structured($setting->name)));

        $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => ['second' => 2]], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        $this->assertSame(['first' => 1], ApiTestCase::withoutTags($snapshot->structured($setting->name)), 'This process keeps the snapshot it read.');
        $last = $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => ['third' => 3]], $this->withTagOf('/api/v1/settings/'.$setting->name, $as));

        $this->assertSame(['first' => 1, 'second' => 2, 'third' => 3], ApiTestCase::withoutTags($last->json('value')));
    }

    public function test_a_setting_that_is_a_single_value_is_refused_as_not_structured(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 3);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);

        $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => ['a' => 1]], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))
            ->assertStatus(422)->assertJsonPath('error.code', 'notStructured');
        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
    }

    public function test_a_setting_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        $setting = $this->declareSetting(SettingType::Structured, []);
        [, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);

        $notReached = $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => ['a' => 1]], $this->withTagOf('/api/v1/settings/'.$setting->name, $as));
        $missing = $this->callOperation('PATCH', '/api/v1/settings/noSuchSetting'.$this->ids->next()->value, ['patch' => ['a' => 1]], $as);

        $notReached->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($missing->assertStatus(403)->getContent(), $notReached->getContent());
    }

    public function test_an_undeclared_input_field_is_refused_and_a_patch_that_is_not_an_object_too(): void
    {
        [$setting, $as] = $this->structured([]);

        $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => ['a' => 1], 'value' => 2], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['value']]]);
        $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => [1, 2]], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['patch']]]);
        $this->callOperation('PATCH', '/api/v1/settings/'.$setting->name, ['patch' => 'text'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['patch']]]);
        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$setting, $as] = $this->structured([]);
        [, $plain] = $this->person([Permission::SystemSettingView]);
        $uri = '/api/v1/settings/'.$setting->name;

        $this->callOperation('PATCH', $uri, ['patch' => ['a' => 1]])->assertStatus(401);
        $this->callOperation('PATCH', $uri, ['patch' => ['a' => 1]], $this->withTagOf($uri, $plain))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->callOperation('PATCH', $uri, ['patch' => ['a' => 1]], $this->withTagOf($uri, $as))->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    /**
     * A structured setting of the test's own, and an admin who reaches it.
     *
     * @param  array<array-key, mixed>  $default  Its default.
     * @return array{0: SettingDeclaration, 1: array<string, string>}
     */
    private function structured(array $default): array
    {
        $setting = $this->declareSetting(SettingType::Structured, $default);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);

        return [$setting, $as];
    }
}
