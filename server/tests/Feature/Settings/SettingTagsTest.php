<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\Catalogue\Permission;
use App\Enums\SettingType;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\System\SystemTestCase;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a setting take the setting's tag (docs/design.md API-26, OPS-9, OPS-16): setting it, changing
 * a part of it and putting it back to its default are each refused `changedSinceRead` from a tag another
 * admin's save moved past, with nothing written and no audit entry, and taken from the current one, answering
 * the setting with the tag its read now gives.
 */
final class SettingTagsTest extends SystemTestCase
{
    use GuardedWrites;

    public function test_each_write_of_a_setting_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        [$otherId, $other] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $record = function (SettingType $type, mixed $default) use ($adminId, $otherId): \Closure {
            return function () use ($type, $default, $adminId, $otherId): string {
                $setting = $this->declareSetting($type, $default);
                $this->permissions->authorizeSetting($adminId, $setting->name);
                $this->permissions->authorizeSetting($otherId, $setting->name);

                return '/api/v1/settings/'.$setting->name;
            };
        };
        $meanwhile = function (string $read) use ($other): void {
            $value = $this->callOperation('GET', $read, headers: $other)->json('value');
            $this->callOperation('PUT', $read, ['value' => is_array($value) ? ['a' => random_int(10, 99)] : random_int(10, 99)], $this->withTagOf($read, $other))->assertStatus(200);
        };
        $stored = static fn (string $read): array => DB::table('settings')->where('name', basename($read))->get()->map(static fn (object $row): array => (array) $row)->all();

        $this->assertStaleRefusedAndCurrentTaken([
            'setSetting' => ['record' => $record(SettingType::Integer, 7), 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read, ['value' => 5], $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
            'changeSetting' => ['record' => $record(SettingType::Structured, ['a' => 1]), 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['patch' => ['b' => 2]], $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
            'clearSetting' => ['record' => $record(SettingType::Integer, 7), 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
        ], $as);
    }
}
