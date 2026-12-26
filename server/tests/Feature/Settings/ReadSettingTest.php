<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\Catalogue\Permission;
use App\Enums\SettingType;
use App\Support\Imports\ImportSettings;
use Illuminate\Support\Facades\DB;
use Tests\Feature\System\SystemTestCase;

/**
 * The operation readSetting: one setting's value in force, read from the table now, a secret showing only whether it is
 * set (OPS-16, SEC-4).
 */
final class ReadSettingTest extends SystemTestCase
{
    public function test_a_setting_reads_its_default_until_a_value_is_stored(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 7);
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->authorizeSetting($adminId, $setting->name);

        $default = $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 8], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        $stored = $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as);

        $this->assertEquals(['key' => $setting->name, 'group' => 'sysSettings', 'secret' => false, 'hasValue' => false, 'type' => 'integer', 'keyed' => false, 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'value' => 7, 'updatedAt' => null, 'default' => 7], self::withoutTags($default->assertStatus(200)->json()));
        $stored->assertStatus(200)->assertJson(['hasValue' => true, 'value' => 8, 'default' => 7]);
        $this->assertSame('no-store', $stored->headers->get('Cache-Control'));
    }

    public function test_the_imports_maps_answer_an_object_with_nothing_stored(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemSettingView]);
        foreach ([ImportSettings::PLAN_MAP, ImportSettings::CHAT_TRANSPORT] as $name) {
            $this->permissions->authorizeSetting($adminId, $name);
            // Kept by key, so never removed whole: a map another test of the run stored is left to it.
            $stored = DB::table('settings')->where('name', $name)->exists();

            $read = $this->callOperation('GET', '/api/v1/settings/'.$name, headers: $as)->assertStatus(200);

            $answer = json_decode((string) $read->getContent());
            $this->assertInstanceOf(\stdClass::class, $answer);
            $this->assertInstanceOf(\stdClass::class, $answer->value, "{$name} answers an object, not a list.");
            $this->assertEquals(new \stdClass, $answer->default, "{$name}'s default is an empty object.");
            $this->assertSame($stored, $answer->hasValue);
            if (! $stored) {
                $this->assertEquals(new \stdClass, $answer->value, "{$name} with nothing stored answers an empty object.");
            }
        }
    }

    public function test_a_secret_shows_only_whether_it_is_set(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'not-a-real-default', true);
        [$adminId, $as] = $this->person([Permission::SystemSettingView]);
        $this->permissions->authorizeSetting($adminId, $setting->name);

        $response = $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as);

        $response->assertStatus(200)->assertJson(['secret' => true, 'hasValue' => false, 'value' => null]);
        $this->assertStringNotContainsString('not-a-real-default', (string) $response->getContent());
    }
}
