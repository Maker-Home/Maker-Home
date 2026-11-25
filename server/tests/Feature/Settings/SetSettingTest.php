<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\SettingType;
use App\Services\Settings\StoredSettings;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\Feature\System\SystemTestCase;

/**
 * The operation setSetting (docs/design.md OPS-16, SEC-4, AUD-9): a value replaces the setting's own,
 * through the audit path; a secret is stored encrypted, never answered, and recorded as changed without
 * its value; a setting once encrypted stays encrypted; a setting kept by key is never replaced whole.
 */
final class SetSettingTest extends SystemTestCase
{
    public function test_a_value_is_stored_audited_and_answered(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'before');
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);

        $response = $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'after'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as));

        $response->assertStatus(200)->assertJson(['key' => $setting->name, 'secret' => false, 'isSet' => true, 'type' => 'text', 'value' => 'after']);
        $this->assertNotNull($response->json('updatedAt'));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('"after"', DB::table('settings')->where('name', $setting->name)->value('value'));
        $entry = DB::table('audit_entries')->where('record_type', 'setting')->where('actor_person_id', $adminId->value)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('setSetting', $entry->operation_id);
        $this->assertStringContainsString('"after"', (string) $entry->changes);
    }

    public function test_a_secret_is_stored_encrypted_never_answered_and_audited_without_its_value(): void
    {
        $setting = $this->declareSetting(SettingType::Text, '', true);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $secret = 'plugin-key-'.$this->ids->next()->value;

        $response = $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $secret], $this->withTagOf('/api/v1/settings/'.$setting->name, $as));

        $response->assertStatus(200)->assertJson(['secret' => true, 'isSet' => true, 'value' => null]);
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
        $row = DB::table('settings')->where('name', $setting->name)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->value);
        $this->assertStringStartsWith('{enc:', (string) $row->encrypted_value);
        $this->assertSame(0, DB::table('audit_entries')->where('changes', 'like', '%'.$secret.'%')->count());
        $this->assertSame(0, DB::table('log_entries')->where('message', 'like', '%'.$secret.'%')->orWhere('context', 'like', '%'.$secret.'%')->count());
        $this->assertSame($secret, $this->freshReader()->text($setting->name));
    }

    public function test_a_setting_once_encrypted_stays_encrypted_on_every_later_change(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'plain');
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);

        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'first', 'secret' => true], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200)->assertJson(['secret' => true]);
        $second = $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'second', 'secret' => false], $this->withTagOf('/api/v1/settings/'.$setting->name, $as));

        $second->assertStatus(200)->assertJson(['secret' => true, 'value' => null]);
        $row = DB::table('settings')->where('name', $setting->name)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->value);
        $this->assertSame('second', $this->freshReader()->text($setting->name));
    }

    public function test_a_value_of_another_type_or_one_its_part_refuses_is_refused_and_nothing_is_stored(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 5);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $this->permissions->reachSetting($adminId, SystemSettings::ORGANIZATION_CURRENCY);

        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'five'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['value']]]);
        $this->callOperation('PUT', '/api/v1/settings/'.SystemSettings::ORGANIZATION_CURRENCY, ['value' => 'dollars'], $this->withTagOf('/api/v1/settings/'.SystemSettings::ORGANIZATION_CURRENCY, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['value']]]);

        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
    }

    public function test_the_secret_flag_is_a_json_true_or_false_and_nothing_else_so_a_secret_is_never_stored_in_the_clear(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'plain');
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $secret = 'plugin-key-'.$this->ids->next()->value;
        $uri = '/api/v1/settings/'.$setting->name;

        $asNumber = $this->callOperation('PUT', $uri, ['value' => $secret, 'secret' => 1], $this->withTagOf($uri, $as));
        $asText = $this->callOperation('PUT', $uri, ['value' => $secret, 'secret' => '1'], $this->withTagOf($uri, $as));
        $inQuery = $this->callOperation('PUT', $uri.'?secret=1', ['value' => $secret], $as);

        foreach ([$asNumber, $asText, $inQuery] as $response) {
            $response->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->assertStringNotContainsString($secret, (string) $response->getContent());
        }
        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
        $this->assertSame(0, DB::table('audit_entries')->where('changes', 'like', '%'.$secret.'%')->count());
    }

    public function test_a_setting_can_be_given_an_empty_value_of_its_type_and_null_is_refused(): void
    {
        $text = $this->declareSetting(SettingType::Text, 'a header');
        $structured = $this->declareSetting(SettingType::Structured, ['a' => 1]);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $text->name);
        $this->permissions->reachSetting($adminId, $structured->name);

        $this->callOperation('PUT', '/api/v1/settings/'.$text->name, ['value' => ''], $this->withTagOf('/api/v1/settings/'.$text->name, $as))->assertStatus(200)->assertJsonPath('value', '');
        $this->assertSame('""', DB::table('settings')->where('name', $text->name)->value('value'));
        $this->callOperation('PUT', '/api/v1/settings/'.$structured->name, ['value' => []], $this->withTagOf('/api/v1/settings/'.$structured->name, $as))->assertStatus(200)->assertJsonPath('value', []);
        $this->assertSame([], $this->freshReader()->structured($structured->name));
        $this->callOperation('PUT', '/api/v1/settings/'.$structured->name, ['value' => ['b' => 2]], $this->withTagOf('/api/v1/settings/'.$structured->name, $as))->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/settings/'.$structured->name, ['value' => new \stdClass], $this->withTagOf('/api/v1/settings/'.$structured->name, $as))->assertStatus(200);
        $this->assertSame('{}', DB::table('settings')->where('name', $structured->name)->value('value'), 'An empty object stays an object.');
        $this->callOperation('PUT', '/api/v1/settings/'.$text->name, ['value' => null], $this->withTagOf('/api/v1/settings/'.$text->name, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['value']]]);
        $this->callOperation('PUT', '/api/v1/settings/'.$text->name, [], $this->withTagOf('/api/v1/settings/'.$text->name, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['value']]]);
        $this->assertSame('""', DB::table('settings')->where('name', $text->name)->value('value'));
    }

    public function test_an_object_is_stored_and_answered_as_an_object_empty_keyed_by_numbers_or_nested(): void
    {
        $structured = $this->declareSetting(SettingType::Structured, ['a' => 1]);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemSettingView]);
        $this->permissions->reachSetting($adminId, $structured->name);
        $uri = '/api/v1/settings/'.$structured->name;
        $values = ['{}', '{"0":1}', '{"people":{},"list":[{}]}', '[]', '[1,2]'];

        foreach ($values as $json) {
            $set = $this->callOperation('PUT', $uri, ['value' => json_decode($json, false, 16, JSON_THROW_ON_ERROR)], $this->withTagOf($uri, $as))->assertStatus(200);
            $read = $this->callOperation('GET', $uri, headers: $as)->assertStatus(200);

            $this->assertSame($json, DB::table('settings')->where('name', $structured->name)->value('value'), $json);
            foreach ([$set, $read] as $answer) {
                $this->assertSame($json, json_encode(json_decode((string) $answer->getContent(), false, 16, JSON_THROW_ON_ERROR)->value, JSON_THROW_ON_ERROR), $json);
            }
        }
    }

    public function test_a_setting_kept_by_key_is_refused_naming_patch_setting_and_its_value_is_left_as_it_was(): void
    {
        $keyed = new SettingDeclaration('sample'.$this->ids->next()->value, SettingType::Structured, [], keyed: true);
        $this->app->make(SettingDeclarations::class)->declare($keyed);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemSettingView]);
        $this->permissions->reachSetting($adminId, $keyed->name);
        $uri = '/api/v1/settings/'.$keyed->name;
        $first = $this->ids->next()->value;
        $this->callOperation('PATCH', $uri, ['patch' => [$first => true]], $this->withTagOf($uri, $as))->assertStatus(200)->assertJson(['keyed' => true]);

        $refused = $this->callOperation('PUT', $uri, ['value' => [$this->ids->next()->value => true]], $this->withTagOf($uri, $as));

        $refused->assertStatus(422)->assertJsonPath('error.code', 'keyedSetting');
        $this->assertStringContainsString('changeSetting', (string) $refused->json('error.devMessage'));
        $this->assertSame([$first => true], json_decode((string) DB::table('settings')->where('name', $keyed->name)->value('value'), true));
        $this->callOperation('GET', $uri, headers: $as)->assertStatus(200)->assertJson(['keyed' => true]);
        $plain = $this->declareSetting(SettingType::Structured, []);
        $this->permissions->reachSetting($adminId, $plain->name);
        $this->callOperation('PUT', '/api/v1/settings/'.$plain->name, ['value' => ['a' => 1]], $this->withTagOf('/api/v1/settings/'.$plain->name, $as))->assertStatus(200)->assertJson(['keyed' => false]);
    }

    public function test_a_setting_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'kept');
        [, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);

        $notReached = $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'changed'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as));
        $missing = $this->callOperation('PUT', '/api/v1/settings/noSuchSetting'.$this->ids->next()->value, ['value' => 'changed'], $as);

        $notReached->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $missing->assertStatus(403);
        $this->assertSame($missing->getContent(), $notReached->getContent());
        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
    }

    public function test_an_undeclared_input_field_is_refused_and_what_is_inside_the_value_is_the_values_own(): void
    {
        $setting = $this->declareSetting(SettingType::Structured, []);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);

        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => ['a' => 1], 'reason' => 'none'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => ['bands' => [['name' => 'young', 'below' => 13]]]], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))
            ->assertStatus(200)->assertJsonPath('value.bands.0.below', 13);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'kept');
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        [, $plain] = $this->person([Permission::SystemSettingView]);
        $uri = '/api/v1/settings/'.$setting->name;

        $this->callOperation('PUT', $uri, ['value' => 'x'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('PUT', $uri, ['value' => 'x'], $this->withTagOf($uri, $plain))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->callOperation('PUT', $uri, ['value' => 'x'], $this->withTagOf($uri, $as))->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
    }

    /**
     * A reader with no snapshot yet, as a process that starts now has.
     */
    private function freshReader(): SettingsReader
    {
        $reader = $this->app->make(StoredSettings::class);
        $reader->refresh();

        return $reader;
    }
}
