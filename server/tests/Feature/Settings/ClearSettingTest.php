<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\SettingType;
use App\Services\Settings\StoredSettings;
use App\Support\Events\EventsSettings;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\System\SystemTestCase;

/**
 * The operation clearSetting (docs/design.md OPS-16, R133): a stored value is removed through the audit
 * path and the setting reads its declared default again, a secret only where its declaration makes it
 * one; a setting with nothing stored is answered the same and nothing is written. A default the
 * setting's check refuses now, as one of a pair checked against each other, is not put back, and the
 * stored value stands; a setting with no check clears as before.
 */
final class ClearSettingTest extends SystemTestCase
{
    public function test_a_stored_value_is_removed_audited_and_the_default_read_again(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 7);
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 9], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);

        $response = $this->callOperation('DELETE', '/api/v1/settings/'.$setting->name, headers: $this->withTagOf('/api/v1/settings/'.$setting->name, $as));

        $response->assertStatus(200);
        $this->assertSame($this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as)->json('etag'), $response->json('etag'), 'The setting is answered as its read now gives it.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
        $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as)
            ->assertStatus(200)->assertJson(['isSet' => false, 'secret' => false, 'type' => 'integer', 'value' => 7, 'updatedAt' => null]);
        $this->assertSame(7, $this->freshReader()->integer($setting->name));
        $entry = DB::table('audit_entries')->where('record_type', 'setting')->where('actor_person_id', $adminId->value)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('clearSetting', $entry->operation_id);
        $this->assertSame('deleted', $entry->action);
    }

    public function test_a_default_its_check_refuses_now_is_not_put_back_whichever_of_the_pair_is_cleared(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $instructor = EventsSettings::INSTRUCTOR_DAYS_AFTER_END;
        $due = RegistrationSettings::ATTENDANCE_DUE_DAYS;
        foreach ([$instructor, $due] as $name) {
            $this->permissions->reachSetting($adminId, $name);
        }
        $put = fn (string $name, int $value): mixed => $this->callOperation('PUT', '/api/v1/settings/'.$name, ['value' => $value], $this->withTagOf('/api/v1/settings/'.$name, $as))->assertStatus(200);

        $put($instructor, 7);
        $put($due, 5);
        $this->callOperation('DELETE', '/api/v1/settings/'.$instructor, headers: $this->withTagOf('/api/v1/settings/'.$instructor, $as))->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonPath('error.fields.value', 'The days after a class that its instructors can take attendance are more than the days after which attendance is due, '.$due.', which is 5.');
        $this->assertSame(7, $this->freshReader()->integer($instructor), 'The default 3 would stand against 5.');

        $put($due, 1);
        $put($instructor, 2);
        $this->callOperation('DELETE', '/api/v1/settings/'.$due, headers: $this->withTagOf('/api/v1/settings/'.$due, $as))->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonPath('error.fields.value', 'The days after which attendance is due are fewer than the days after a class that its instructors can take attendance, '.$instructor.', which is 2.');
        $this->assertSame(1, $this->freshReader()->integer($due), 'The default 2 would stand against 2.');

        $put($instructor, 7);
        $this->callOperation('DELETE', '/api/v1/settings/'.$due, headers: $this->withTagOf('/api/v1/settings/'.$due, $as))->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/settings/'.$instructor, headers: $this->withTagOf('/api/v1/settings/'.$instructor, $as))->assertStatus(200);
        $this->assertSame([2, 3], [$this->freshReader()->integer($due), $this->freshReader()->integer($instructor)], 'Each clears where its default passes.');
    }

    public function test_a_setting_answers_its_declared_default_while_set_and_none_for_a_declared_secret(): void
    {
        $setting = $this->declareSetting(SettingType::Structured, ['limit' => 3]);
        $secret = $this->declareSetting(SettingType::Text, 'kept', true);
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $this->permissions->reachSetting($adminId, $secret->name);

        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => ['limit' => 9]], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200)->assertJsonPath('default', ['limit' => 3]);
        $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as)->assertStatus(200)
            ->assertJson(['isSet' => true, 'value' => ['limit' => 9], 'default' => ['limit' => 3]]);
        $this->callOperation('PUT', '/api/v1/settings/'.$secret->name, ['value' => 'changed'], $this->withTagOf('/api/v1/settings/'.$secret->name, $as))->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/settings/'.$secret->name, headers: $as)->assertStatus(200)->assertJsonPath('default', null)->assertJsonPath('value', null);
        $this->assertStringNotContainsString('kept', (string) $read->getContent());
    }

    public function test_one_setting_s_history_is_found_by_its_key_across_put_back_and_each_entry_names_it(): void
    {
        $setting = $this->declareSetting(SettingType::Integer, 7);
        $other = $this->declareSetting(SettingType::Integer, 7);
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemAuditEntryView]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $this->permissions->reachSetting($adminId, $other->name);
        $uri = '/api/v1/settings/'.$setting->name;
        $this->callOperation('PUT', $uri, ['value' => 8], $this->withTagOf($uri, $as))->assertStatus(200);
        $this->callOperation('PUT', $uri, ['value' => 9], $this->withTagOf($uri, $as))->assertStatus(200);
        $this->callOperation('DELETE', $uri, headers: $this->withTagOf($uri, $as))->assertStatus(200);
        $this->callOperation('PUT', $uri, ['value' => 10], $this->withTagOf($uri, $as))->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/settings/'.$other->name, ['value' => 11], $this->withTagOf('/api/v1/settings/'.$other->name, $as))->assertStatus(200);

        $entries = (array) $this->callOperation('GET', '/api/v1/auditEntries?limit=50&settingKey='.$setting->name, headers: $as)->assertStatus(200)->json('items');

        $values = [];
        foreach ($entries as $entry) {
            $this->assertIsArray($entry);
            $byField = array_column((array) $entry['changes'], null, 'field');
            $this->assertArrayHasKey('name', $byField, 'Each entry names the setting.');
            $this->assertContains($setting->name, [$byField['name']['before'], $byField['name']['after']]);
            $values[] = [$byField['value']['before'] ?? null, $byField['value']['after'] ?? null];
        }
        $this->assertSame([[null, '10'], ['9', null], ['8', '9'], [null, '8']], $values, 'Newest first: set, set again, put back, set, and nothing of the other setting.');
        $this->assertCount(2, array_unique(array_column(array_column($entries, 'record'), 'id')), 'The value set after the put back is a row of its own.');
        $this->callOperation('GET', '/api/v1/auditEntries?settingKey=not-a-key', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['settingKey']]]);
    }

    public function test_a_setting_kept_secret_by_its_writer_is_plain_again_once_put_back(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'the default');
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $secret = 'plugin-key-'.$this->ids->next()->value;
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => $secret, 'secret' => true], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200)->assertJson(['secret' => true]);

        $this->callOperation('DELETE', '/api/v1/settings/'.$setting->name, headers: $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as)
            ->assertStatus(200)->assertJson(['secret' => false, 'isSet' => false, 'value' => 'the default']);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'plain now'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200)->assertJson(['secret' => false, 'value' => 'plain now']);
        $this->assertSame(0, DB::table('audit_entries')->where('changes', 'like', '%'.$secret.'%')->count());
    }

    public function test_a_declared_secret_stays_a_secret_once_put_back(): void
    {
        $setting = $this->declareSetting(SettingType::Text, '', true);
        [$adminId, $as] = $this->person([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'key-'.$this->ids->next()->value], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);

        $this->callOperation('DELETE', '/api/v1/settings/'.$setting->name, headers: $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/settings/'.$setting->name, headers: $as)
            ->assertStatus(200)->assertJson(['secret' => true, 'isSet' => false, 'value' => null]);
    }

    public function test_a_setting_kept_by_key_is_refused_and_left_whole_and_is_emptied_by_a_patch(): void
    {
        $keyed = new SettingDeclaration('sample'.$this->ids->next()->value, SettingType::Structured, [], keyed: true);
        $this->app->make(SettingDeclarations::class)->declare($keyed);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit, Permission::SystemSettingView]);
        $this->permissions->reachSetting($adminId, $keyed->name);
        $uri = '/api/v1/settings/'.$keyed->name;
        $first = $this->ids->next()->value;
        $this->callOperation('PATCH', $uri, ['patch' => [$first => true]], $this->withTagOf($uri, $as))->assertStatus(200);
        $before = DB::table('audit_entries')->count();

        $refused = $this->callOperation('DELETE', $uri, headers: $this->withTagOf($uri, $as));

        $refused->assertStatus(422)->assertJsonPath('error.code', 'keyedSetting');
        $this->assertStringContainsString('changeSetting', (string) $refused->json('error.devMessage'));
        $this->assertSame([$first => true], json_decode((string) DB::table('settings')->where('name', $keyed->name)->value('value'), true));
        $this->assertSame($before, DB::table('audit_entries')->count(), 'Nothing is written.');
        $this->callOperation('PATCH', $uri, ['patch' => [$first => null]], $this->withTagOf($uri, $as))->assertStatus(200);
        $this->assertSame('{}', DB::table('settings')->where('name', $keyed->name)->value('value'), 'Emptied in place, it is still the object.');
    }

    public function test_a_setting_with_nothing_stored_is_answered_the_same_and_nothing_is_written(): void
    {
        $setting = $this->declareSetting(SettingType::Boolean, false);
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $before = DB::table('audit_entries')->count();

        $this->callOperation('DELETE', '/api/v1/settings/'.$setting->name, headers: $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);

        $this->assertSame($before, DB::table('audit_entries')->count());
        $this->assertSame(0, DB::table('settings')->where('name', $setting->name)->count());
    }

    public function test_a_setting_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'kept');
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'stored'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        [, $other] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);

        $notReached = $this->callOperation('DELETE', '/api/v1/settings/'.$setting->name, headers: $this->withTagOf('/api/v1/settings/'.$setting->name, $other));
        $missing = $this->callOperation('DELETE', '/api/v1/settings/noSuchSetting'.$this->ids->next()->value, headers: $other);

        $notReached->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($missing->assertStatus(403)->getContent(), $notReached->getContent());
        $this->assertSame('"stored"', DB::table('settings')->where('name', $setting->name)->value('value'));
    }

    public function test_an_undeclared_input_field_is_refused_and_nothing_is_removed(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'kept');
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'stored'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);

        $this->callOperation('DELETE', '/api/v1/settings/'.$setting->name.'?now=1', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('DELETE', '/api/v1/settings/'.$setting->name, ['reason' => 'none'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame('"stored"', DB::table('settings')->where('name', $setting->name)->value('value'));
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        $setting = $this->declareSetting(SettingType::Text, 'kept');
        [$adminId, $as] = $this->person([Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $this->permissions->reachSetting($adminId, $setting->name);
        $this->callOperation('PUT', '/api/v1/settings/'.$setting->name, ['value' => 'stored'], $this->withTagOf('/api/v1/settings/'.$setting->name, $as))->assertStatus(200);
        [, $plain] = $this->person([Permission::SystemSettingView]);
        $uri = '/api/v1/settings/'.$setting->name;

        $this->callOperation('DELETE', $uri)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('DELETE', $uri, headers: $this->withTagOf($uri, $plain))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->callOperation('DELETE', $uri, headers: $this->withTagOf($uri, $as))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame('"stored"', DB::table('settings')->where('name', $setting->name)->value('value'));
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
