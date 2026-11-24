<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\LogContextKey;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\WorkingStore;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Services\IntegrationKeys\KeyHealth;
use App\Support\IntegrationKeys\KeyText;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\StaticSettings;

/**
 * A key presented in `MH-Integration-Key` (docs/design.md API-22, API-17, SEC-54, PRM-14, INT-14,
 * SEC-7): a live key is the caller, alone or beside a person's token, and is stamped as having called at
 * most once every ten seconds; a wrong secret behind a right short id, a revoked key, a key past its end and a
 * replaced key's old text are refused at once and counted as refused credentials; a key alone never
 * reaches what needs a person; and a stated address is believed from a frontend's key and from no other.
 */
final class KeyCallsTest extends IntegrationKeysTestCase
{
    public function test_a_live_key_calls_alone_and_is_stamped_at_most_once_every_ten_seconds(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $this->travelTo(now()->addMinutes(5)->startOfSecond());
        $first = now()->utc();

        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($made['key']))->assertStatus(200);
        $this->travel(9)->seconds();
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))
            ->assertStatus(200)->assertJsonPath('lastUsedAt', $first->format('Y-m-d\TH:i:s\Z'));
        $this->travel(1)->seconds();
        $second = now()->utc();
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])
            ->assertStatus(200)->assertJsonPath('lastUsedAt', $second->format('Y-m-d\TH:i:s\Z'));
        $this->assertSame(0, DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $made['id'])->where('action', 'updated')->count(), 'A call writes no audit entry.');
    }

    public function test_a_wrong_secret_with_a_right_id_is_refused_and_counted_as_a_refused_credential(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $text = KeyText::parse($made['key']);
        $this->assertInstanceOf(KeyText::class, $text);
        $wrong = KeyText::PREFIX.$text->shortId.'_'.strrev($text->secret);
        $this->assertNotSame($made['key'], $wrong);

        $this->callOperation('GET', '/api/v1/integrationKeys', headers: $this->withKey($wrong))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/integrationKeys', headers: $this->withKey('mhk_notakey'))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertSame([2], $this->badCredentials());
        $this->assertNull(DB::table('key_activity')->join('integration_keys', 'integration_keys.id', '=', 'key_activity.integration_key_id')
            ->where('integration_keys.public_id', $made['id'])->value('last_used_at'), 'A refused call is not a call of the key.');
    }

    public function test_a_revoked_key_and_a_key_past_its_end_are_refused_at_once(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System, Area::Members]), Permission::ReportsReportRunExportPersonalData]);
        $revoked = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $ending = $this->makeKey($admin['headers'], ['system.integrationKey.view', 'members.person.identify', 'members.personList.view'], ['expiresAt' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($revoked['key']))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($ending['key']))->assertStatus(200);

        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$revoked['id'], $admin['headers']))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($revoked['key']))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->travel(61)->minutes();
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($ending['key']))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertSame(2, array_sum($this->badCredentials()));
    }

    public function test_a_revoked_key_sent_to_a_public_operation_is_refused_as_its_contract_says(): void
    {
        $admin = $this->admin();
        $revoked = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $this->callOperation('GET', '/api/v1/health', headers: $this->withKey($revoked['key']))->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$revoked['id'], $admin['headers']))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/health', headers: $this->withKey($revoked['key']))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/health')->assertStatus(200);
    }

    public function test_a_replaced_keys_old_text_stops_at_once_and_the_new_one_works(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);

        $replaced = $this->callOperation('POST', '/api/v1/integrationKeys/'.$made['id'].'/replace', headers: $admin['headers']);

        $replaced->assertStatus(201)->assertJsonPath('integrationKey.id', $made['id']);
        $new = (string) $replaced->json('key');
        $this->assertNotSame($made['key'], $new);
        $this->assertSame(KeyText::parse($made['key'])?->shortId, KeyText::parse($new)?->shortId, 'The key keeps its short id.');
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($made['key']))->assertStatus(401);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($new))->assertStatus(200);
        $this->assertSame(1, $this->entries($made['id'], 'updated'));
        $changes = (string) DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $made['id'])->where('action', 'updated')->value('changes');
        $this->assertStringContainsString('{"field": "secretHash", "auditClass": "secret"}', $changes, 'The trail says the secret changed.');
        $this->assertStringNotContainsString((string) KeyText::parse($new)?->secretHash(), $changes, 'And never what it is.');
    }

    public function test_a_key_alone_never_reaches_an_operation_that_needs_a_person(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $as = $this->withKey($made['key']);

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $as)->assertStatus(200);
        // No key makes a key (PRM-14).
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'By a key', 'permissions' => ['system.integrationKey.view']], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$made['id'], ['name' => 'Renamed by a key'], $this->withTagOf('/api/v1/integrationKeys/'.$made['id'], $as))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$made['id'], $as))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull(DB::table('integration_keys')->where('public_id', $made['id'])->value('revoked_at'));
    }

    public function test_a_stated_address_is_believed_from_a_frontends_key_and_from_no_other(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state']);
        $general = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $target = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $stated = '198.51.100.23';

        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'Through the frontend'],
            $this->withTagOf('/api/v1/integrationKeys/'.$target['id'], [...$admin['headers'], ...$this->withKey($frontend['key']), 'MH-Caller-Address' => $stated]))->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'Through another key'],
            $this->withTagOf('/api/v1/integrationKeys/'.$target['id'], [...$admin['headers'], ...$this->withKey($general['key']), 'MH-Caller-Address' => $stated]))->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'With no key'],
            $this->withTagOf('/api/v1/integrationKeys/'.$target['id'], [...$admin['headers'], 'MH-Caller-Address' => $stated]))->assertStatus(200);

        $entries = DB::table('audit_entries')->where('record_type', 'integrationKey')->where('record_public_id', $target['id'])->where('action', 'updated')
            ->orderBy('sequence')->get(['stated_address', 'connection_address', 'address_vouched_by', 'vouching_integration_key_id', 'actor_person_id'])
            ->map(static fn (object $row): array => (array) $row)->all();
        $this->assertSame([
            ['stated_address' => $stated, 'connection_address' => $this->address, 'address_vouched_by' => 'frontendKey', 'vouching_integration_key_id' => $frontend['id'], 'actor_person_id' => $admin['personId']],
            ['stated_address' => null, 'connection_address' => $this->address, 'address_vouched_by' => 'none', 'vouching_integration_key_id' => null, 'actor_person_id' => $admin['personId']],
            ['stated_address' => null, 'connection_address' => $this->address, 'address_vouched_by' => 'none', 'vouching_integration_key_id' => null, 'actor_person_id' => $admin['personId']],
        ], ApiTestCase::withoutTags($entries));
    }

    public function test_a_refused_token_beside_a_frontends_key_is_counted_against_the_address_it_states(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state']);
        $general = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $stated = '198.51.100.'.random_int(1, 254);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: [...$this->withKey($frontend['key']), 'Authorization' => 'Bearer ended', 'MH-Caller-Address' => $stated])
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: [...$this->withKey($general['key']), 'Authorization' => 'Bearer ended', 'MH-Caller-Address' => $stated])
            ->assertStatus(401);

        $counted = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::BadCredential->value)->where('subject', $stated)->sum('count');
        $this->assertSame(1, (int) $counted, 'The frontend\'s refusal is counted where its person is.');
        $this->assertSame([1], $this->badCredentials(), 'Only the key that may not state an address is counted at the connection.');
    }

    public function test_a_key_alone_answered_with_peoples_records_is_recorded_as_an_export_and_a_call_without_them_is_not(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System, Area::Members]), Permission::ReportsReportRunExportPersonalData]);
        $reader = $this->makeKey($admin['headers'], ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'system.integrationKey.view'], ['expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')]);

        // Only the test's own person is on the page, so the answer holds one person whatever else the run left.
        $people = $this->callOperation('GET', '/api/v1/people?limit=3&search='.urlencode((string) $admin['person']->display_name), headers: $this->withKey($reader['key']));
        $this->assertSame(200, $people->getStatusCode(), (string) $people->getContent());
        $this->assertSame([$admin['personId']], array_column((array) $people->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/integrationKeys', headers: $this->withKey($reader['key']))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people?limit=3', headers: [...$admin['headers'], ...$this->withKey($reader['key'])])->assertStatus(200);

        $exports = DB::table('audit_entries')->where('type', 'sensitiveRead')->where('action', 'exported')->where('record_type', 'integrationKey')->where('record_public_id', $reader['id'])->get();
        $this->assertCount(1, $exports, 'Only the call by the key alone to an operation that reads personal data.');
        $export = $exports->first();
        $this->assertNotNull($export);
        $this->assertSame(['integrationKey', $reader['id'], 'listPeople', $this->address], [$export->actor_type, $export->actor_integration_key_id, $export->operation_id, $export->connection_address]);
        $facts = [];
        foreach ((array) json_decode((string) $export->changes, true) as $change) {
            $this->assertIsArray($change);
            $facts[(string) $change['field']] = $change['after'] ?? null;
        }
        $this->assertSame(['peopleCount' => 1, 'sentTo' => $this->address], ApiTestCase::withoutTags($facts));
    }

    public function test_a_frontends_key_alone_reaches_only_what_the_public_can(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state']);

        $this->callOperation('GET', '/api/v1/integrationKeys', headers: $this->withKey($frontend['key']))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/health', headers: $this->withKey($frontend['key']))->assertStatus(200);
    }

    public function test_a_refused_key_beside_a_live_token_is_refused_counted_and_not_stamped(): void
    {
        $admin = $this->admin();
        $revoked = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$revoked['id'], $admin['headers']))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: [...$admin['headers'], ...$this->withKey($revoked['key'])])
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: [...$admin['headers'], ...$this->withKey('mhk_000000000000_00000000000000000000000000000000')])
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertSame(2, array_sum($this->badCredentials()));
        $this->assertNull($this->lastCalled($revoked['id']), 'A refused key is not stamped.');
    }

    public function test_a_live_key_beside_a_refused_token_is_refused_and_counted(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);

        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: ['Authorization' => 'Bearer not-a-token', ...$this->withKey($made['key'])])
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertSame(1, array_sum($this->badCredentials()));
    }

    public function test_a_key_calling_from_a_new_address_counts_a_security_event_and_its_calls_are_counted_by_day(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $first = '192.0.2.'.(10 + (int) hexdec(substr(md5($made['id']), 0, 2)) % 200);
        $other = '2001:db8:aa:'.dechex((int) hexdec(substr(md5($made['id']), 2, 3))).'::7';

        $this->callFrom($first, $made['key']);
        $this->callFrom($first, $made['key']);
        $this->assertSame(0, $this->newAddressEvents($made['id']), 'The first address a key calls from raises nothing.');
        $this->callFrom($other, $made['key']);
        $this->callFrom(str_replace('::7', '::8', $other), $made['key']);
        $this->assertSame(1, $this->newAddressEvents($made['id']), 'A new address raises one event; the same /64 is not new.');
        $this->travel(1)->days();
        $this->callFrom($first, $made['key']);

        $this->assertSame(1, $this->newAddressEvents($made['id']), 'An address seen on an earlier day is not new.');
        $key = $this->app->make(IntegrationKeyService::class)->find($made['id']);
        $this->assertInstanceOf(IntegrationKey::class, $key);
        $addresses = $this->app->make(KeyAddresses::class);
        $this->assertSame([$first, '2001:db8:aa:'.dechex((int) hexdec(substr(md5($made['id']), 2, 3))).'::/64'], $addresses->of($key));
        $this->assertSame(4, $addresses->callsOn($key, now()->subDay()));
        $this->assertSame(1, $addresses->callsOn($key, now()));
    }

    public function test_a_key_alone_is_limited_by_the_key_and_not_by_its_address(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $settings = new StaticSettings($values);
        $settings->set(RateLimitSettings::perSource(RateLimitClass::SignedInMember), 2);
        $this->app->instance(SettingsReader::class, $settings);
        $admin = $this->admin([...self::everyPermissionOf([Area::System, Area::Members]), Permission::ReportsReportRunExportPersonalData]);
        $made = $this->makeKey($admin['headers'], ['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view'], ['expiresAt' => now()->addDays(5)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $path = '/api/v1/people/'.$admin['personId'];

        $this->callFrom('198.51.100.61', $made['key'], $path)->assertStatus(200);
        $this->callFrom('198.51.100.62', $made['key'], $path)->assertStatus(200);
        $this->callFrom('198.51.100.61', $made['key'], $path)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->assertTrue($this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::OverLimit->value)->where('counted_by', 'key')->where('subject', $made['id'])->exists());
    }

    public function test_a_key_that_calls_a_little_more_often_than_expected_never_reads_quiet(): void
    {
        $admin = $this->admin();
        $this->travelTo(now()->startOfMinute());
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view'], ['heartbeatIntervalSeconds' => 60]);

        for ($call = 0; $call < 8; $call++) {
            $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))->assertStatus(200)->assertJsonPath('quiet', false);
            $this->travel(44)->seconds();
            $this->callers->proveSecondFactor($admin['session']);
            $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])->assertStatus(200)->assertJsonPath('quiet', false);
            $this->travel(1)->seconds();
        }
    }

    public function test_a_stamp_inside_ten_seconds_locks_no_row(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $key = $this->app->make(IntegrationKeyService::class)->find($made['id']);
        $this->assertInstanceOf(IntegrationKey::class, $key);
        $health = $this->app->make(KeyHealth::class);
        $health->stamp($key, null);
        $this->travel(9)->seconds();

        $lockedByUs = DB::transaction(static function () use ($health, $key): bool {
            $health->stamp($key, null);

            return (bool) DB::selectOne('SELECT xmax::text = (pg_current_xact_id()::text) AS locked FROM key_activity WHERE integration_key_id = ?', [$key->id])?->locked;
        });

        $this->assertFalse($lockedByUs, 'A call inside ten seconds neither writes nor locks the stamp row.');
        $this->assertSame(1, DB::table('key_activity')->where('integration_key_id', $key->id)->count());
    }

    public function test_the_log_context_names_the_frontends_key_that_vouched(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::System]), Permission::SystemCallerAddressState]);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state']);

        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: [...$admin['headers'], ...$this->withKey($frontend['key']), 'MH-Caller-Address' => '198.51.100.24'])->assertStatus(200);

        $this->assertSame($frontend['id'], $this->app->make(Context::class)->get(LogContextKey::VouchingIntegrationKeyId->value));
    }

    /**
     * The counts of the refused-credential rows of this test's address.
     *
     * @return list<int>
     */
    private function badCredentials(): array
    {
        $prefix = implode(':', array_slice(explode(':', $this->address), 0, 4)).'::/64';
        $counts = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::BadCredential->value)->where('subject', $prefix)->pluck('count');

        return array_values(array_map(static fn (mixed $count): int => (int) $count, $counts->all()));
    }

    /**
     * Call the list of keys, or a path, with a key alone from an address.
     *
     * @param  string  $address  The connection's address.
     * @param  string  $key  The key's text.
     * @param  string  $path  The path.
     * @return TestResponse<Response>
     */
    private function callFrom(string $address, string $key, string $path = '/api/v1/integrationKeys?limit=1'): TestResponse
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        $response = $this->callOperation('GET', $path, headers: $this->withKey($key));
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);

        return $response;
    }

    /**
     * How many calls from a new address a key has raised.
     *
     * @param  string  $keyId  The key's id.
     */
    private function newAddressEvents(string $keyId): int
    {
        return (int) $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::KeyNewAddress->value)->where('subject', 'like', $keyId.' %')->sum('count');
    }

    /**
     * When a key was last stamped as calling.
     *
     * @param  string  $keyId  The key's id.
     */
    private function lastCalled(string $keyId): mixed
    {
        return DB::table('key_activity')->join('integration_keys', 'integration_keys.id', '=', 'key_activity.integration_key_id')
            ->where('integration_keys.public_id', $keyId)->value('last_used_at');
    }
}
