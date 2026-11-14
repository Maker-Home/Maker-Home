<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SettingType;
use App\Support\Imports\ImportSettings;
use Illuminate\Support\Facades\DB;
use Tests\Feature\System\SystemTestCase;

/**
 * The operation readSetting (docs/design.md OPS-16, SEC-4): one setting's value in force, read from the
 * table now; a secret shows only whether it is set.
 */
final class ReadSettingTest extends SystemTestCase
{
    public function test_a_setting_reads_its_default_until_a_value_is_stored(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 7);
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingManage]);
        $this->permissions->reachSetting($adminId, $setting->name);

        $default = $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 8], $as)->assertStatus(200);
        $stored = $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as);

        $default->assertStatus(200)->assertExactJson(['key' => $setting->name, 'secret' => false, 'isSet' => false, 'type' => 'integer', 'keyed' => false, 'value' => 7, 'updatedAt' => null, 'default' => 7]);
        $stored->assertStatus(200)->assertJson(['isSet' => true, 'value' => 8, 'default' => 7]);
        $this->assertSame('no-store', $stored->headers->get('Cache-Control'));
    }

    public function test_the_imports_maps_answer_an_object_with_nothing_stored(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemSettingView]);
        foreach ([ImportSettings::PLAN_MAP, ImportSettings::CHAT_TRANSPORT] as $name) {
            $this->permissions->reachSetting($adminId, $name);
            // Kept by key, so never removed whole: a map another test of the run stored is left to it.
            $stored = DB::table('settings')->where('name', $name)->exists();

            $read = $this->callOperation('GET', '/api/v1/settings/'.$name, headers: $as)->assertStatus(200);

            $answer = json_decode((string) $read->getContent());
            $this->assertInstanceOf(\stdClass::class, $answer);
            $this->assertInstanceOf(\stdClass::class, $answer->value, "{$name} answers an object, not a list.");
            $this->assertEquals(new \stdClass, $answer->default, "{$name}'s default is an empty object.");
            $this->assertSame($stored, $answer->isSet);
            if (! $stored) {
                $this->assertEquals(new \stdClass, $answer->value, "{$name} with nothing stored answers an empty object.");
            }
        }
    }

    public function test_a_secret_shows_only_whether_it_is_set(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'not-a-real-default', true);
        [$adminId, $as] = $this->person([Permission::SystemSettingView]);
        $this->permissions->reachSetting($adminId, $setting->name);

        $response = $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as);

        $response->assertStatus(200)->assertJson(['secret' => true, 'isSet' => false, 'value' => null]);
        $this->assertStringNotContainsString('not-a-real-default', (string) $response->getContent());
    }

    public function test_a_setting_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'x');
        [, $as] = $this->person([Permission::SystemSettingView]);

        $notReached = $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as);
        $missing = $this->callOperation('GET', '/api/v1/settings/noSuchSetting'.$this->ids->next()->value, headers: $as);
        $malformed = $this->callOperation('GET', '/api/v1/settings/Not-A-Key', headers: $as);

        $notReached->assertStatus(404);
        $malformed->assertStatus(404);
        $this->assertSame($missing->assertStatus(404)->getContent(), $notReached->getContent());
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'x');
        [$adminId, $as] = $this->person([Permission::SystemSettingView]);
        $this->permissions->reachSetting($adminId, $setting->name);

        $this->callOperation('GET', '/api/v1/settings/'.$setting->name.'?reveal=yes', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reveal']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'x');
        [, $plain] = $this->person();
        [$memberId, $personal] = $this->person([Permission::SystemSettingView], TokenScope::PersonalToken);
        $this->permissions->reachSetting($memberId, $setting->name);

        $this->callOperation('GET', '/api/v1/settings/'.$setting->name)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
