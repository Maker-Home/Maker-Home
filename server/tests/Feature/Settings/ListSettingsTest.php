<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Models\Settings\Setting;
use App\Support\Access\AccessSettings;
use App\Support\Billing\BillingSettings;
use App\Support\Notifications\NotificationSettings;
use App\Support\People\PeopleSettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Reports\ReportsSettings;
use App\Support\Sessions\AgeLineSettings;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\Feature\System\SystemTestCase;
use Tests\Support\FakeActorContext;

/**
 * The operation listSettings: every declared setting, the ground's and every part's, in name order, a page at a time, a
 * secret showing only whether it is set (OPS-9, OPS-16, SEC-4).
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

    public function test_the_filter_by_key_lists_the_settings_of_those_keys_alone_in_name_order(): void
    {
        [, $as] = $this->person([Permission::SystemSettingView]);

        $listed = $this->callOperation('GET', '/api/v1/settings?key='.SystemSettings::STORED_LOG_KEEP_DAYS.','.RateLimitSettings::SECURITY_EVENT_KEEP_DAYS.',noSuchSetting', headers: $as)->assertStatus(200);

        $expected = [SystemSettings::STORED_LOG_KEEP_DAYS, RateLimitSettings::SECURITY_EVENT_KEEP_DAYS];
        sort($expected, SORT_STRING);
        $this->assertSame($expected, array_column((array) $listed->json('items'), 'key'), 'The keys named, in name order; a key no part declares names none.');
    }

    public function test_each_setting_answers_the_group_its_part_declares_and_what_its_value_names(): void
    {
        [, $as] = $this->person([Permission::SystemSettingView]);

        $answered = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/settings?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $this->assertIsArray($item);
                $answered[$item['key']] = $item;
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        $expected = [
            AccessSettings::DOOR_UNLOCK_MAX_SECONDS => SettingGroup::Access,
            NotificationSettings::EMAIL_TRANSPORT => SettingGroup::Communications,
            BillingSettings::CHARGE_FROM_HOUR => SettingGroup::Financials,
            AgeLineSettings::DEFAULT_LINES => SettingGroup::Programs,
            ReportsSettings::ROW_LIMIT => SettingGroup::Reports,
            SystemSettings::ORGANIZATION_NAME => SettingGroup::OpsSettings,
            SystemSettings::ALERT_TRANSPORT => SettingGroup::SysSettings,
        ];
        foreach ($expected as $key => $group) {
            $this->assertSame($group->value, $answered[$key]['group'] ?? null, $key);
        }
        $this->assertSame('messageTransportInterface', $answered[SystemSettings::ALERT_TRANSPORT]['pluginCapability']);
        $this->assertNull($answered[SystemSettings::ALERT_TRANSPORT]['transportSetting']);
        $this->assertSame(SystemSettings::ALERT_TRANSPORT, $answered[SystemSettings::ALERT_DESTINATION]['transportSetting']);
        $this->assertNull($answered[SystemSettings::ALERT_DESTINATION]['pluginCapability']);
        $this->assertNull($answered[SystemSettings::ORGANIZATION_NAME]['pluginCapability']);
        $this->assertSame('integer', $answered[PeopleSettings::AGE_BANDS]['itemType']);
        $this->assertNull($answered[AgeLineSettings::DEFAULT_LINES]['itemType']);
    }

    public function test_a_stored_value_of_a_setting_no_longer_declared_is_passed_over_and_cannot_be_read(): void
    {
        $removed = 'rateLimitBadCredentialPerMinute';
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($removed): void {
            DB::transaction(static function () use ($removed): void {
                $row = new Setting(['name' => $removed]);
                $row->value = '1';
                $row->save();
            });
        });
        $this->app->forgetInstance(SettingsReader::class);
        [, $as] = $this->person([Permission::SystemSettingView]);

        $this->assertFalse($this->app->make(SettingsReader::class)->has($removed), 'The setting is not declared.');
        $this->assertSame(RateLimitSettings::defaultFailuresPerMinute(RateLimitClass::IncomingNotification), $this->app->make(SettingsReader::class)->integer(RateLimitSettings::failuresPerMinute(RateLimitClass::IncomingNotification)));
        $keys = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/settings?limit=100'.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $keys[] = is_array($item) ? $item['key'] : null;
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));
        $this->assertNotContains($removed, $keys);
        // The caller is given no setting by name, so it holds the key for no setting and an undeclared one is refused as any other.
        $this->callOperation('GET', '/api/v1/settings/'.$removed, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }
}
