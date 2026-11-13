<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SettingType;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\Feature\System\SystemTestCase;

/**
 * The operation listSettings (docs/design.md OPS-9, OPS-16, SEC-4): every declared setting, the ground's
 * and every part's, in name order, a page at a time; a secret shows only whether it is set.
 */
final class ListSettingsTest extends SystemTestCase
{
    public function test_every_declared_setting_is_listed_in_name_order_a_page_at_a_time(): void
    {
        $secret = $this->declareSetting(SettingType::Text, 'hidden-default', true);
        [, $as] = $this->person([Permission::SystemSettingView]);

        $keys = [];
        $values = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/settings?limit=7'.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            /** @var list<array{key: string, value: mixed}> $items */
            $items = $response->json('items');
            $this->assertLessThanOrEqual(7, count($items));
            foreach ($items as $item) {
                $keys[] = $item['key'];
                $values[$item['key']] = $item['value'];
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        $declared = array_keys($this->app->make(SettingDeclarations::class)->all());
        sort($declared, SORT_STRING);
        $this->assertSame($declared, $keys);
        $this->assertContains(RateLimitSettings::SECURITY_EVENT_KEEP_DAYS, $keys);
        $this->assertIsInt($values[SystemSettings::STORED_LOG_KEEP_DAYS]);
        $this->assertNull($values[$secret->name]);
    }

    public function test_a_cursor_this_list_did_not_give_is_refused_and_an_undeclared_field_too(): void
    {
        [, $as] = $this->person([Permission::SystemSettingView]);

        $this->callOperation('GET', '/api/v1/settings?cursor=notOne', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/settings?cursor='.$this->cursorOfAnotherList(), headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/settings?search=rate', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['search']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse_and_its_answer_is_not_stored(): void
    {
        [, $plain] = $this->person();
        [, $personal] = $this->person([Permission::SystemSettingView], TokenScope::PersonalToken);
        [, $as] = $this->person([Permission::SystemSettingView]);

        $this->callOperation('GET', '/api/v1/settings')->assertStatus(401);
        $this->callOperation('GET', '/api/v1/settings', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/settings', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertSame('no-store', $this->callOperation('GET', '/api/v1/settings', headers: $as)->headers->get('Cache-Control'));
    }

    /**
     * A cursor the audit list gave out, over a record with two entries.
     */
    private function cursorOfAnotherList(): string
    {
        $setting = $this->declareSetting(SettingType::Integer, 0);
        [$adminId, $as] = $this->person([Permission::SystemSettingManage, Permission::SystemAuditView]);
        $this->permissions->reachSetting($adminId, $setting->name);
        foreach ([1, 2] as $value) {
            $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $value], $as)->assertStatus(200);
        }
        $recordId = (string) DB::table('settings')->where('name', $setting->name)->value('public_id');
        $cursor = $this->callOperation('GET', '/api/v1/auditEntries?recordKind=setting&recordId='.$recordId.'&limit=1', headers: $as)->assertStatus(200)->json('nextCursor');
        $this->assertIsString($cursor);

        return $cursor;
    }
}
