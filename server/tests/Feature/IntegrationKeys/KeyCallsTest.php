<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventKind;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\IntegrationKeys\KeyText;
use Illuminate\Support\Facades\DB;

/**
 * A key presented in `MH-Integration-Key` (docs/design.md API-22, API-17, SEC-54, PRM-14, INT-14,
 * SEC-7): a live key is the caller, alone or beside a person's token, and is stamped as having called at
 * most once a minute; a wrong secret behind a right short id, a revoked key, a key past its end and a
 * replaced key's old text are refused at once and counted as refused credentials; a key alone never
 * reaches what needs a person; and a stated address is believed from a frontend's key and from no other.
 */
final class KeyCallsTest extends IntegrationKeysTestCase
{
    public function test_a_live_key_calls_alone_and_is_stamped_at_most_once_a_minute(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $this->travelTo(now()->addMinutes(5)->startOfSecond());
        $first = now()->utc();

        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($made['key']))->assertStatus(200);
        $this->travel(30)->seconds();
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))
            ->assertStatus(200)->assertJsonPath('lastCalledAt', $first->format('Y-m-d\TH:i:s\Z'));
        $this->travel(31)->seconds();
        $second = now()->utc();
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])
            ->assertStatus(200)->assertJsonPath('lastCalledAt', $second->format('Y-m-d\TH:i:s\Z'));
        $this->assertSame(0, DB::table('audit_entries')->where('record_kind', 'integrationKey')->where('record_public_id', $made['id'])->where('action', 'updated')->count(), 'A call writes no audit entry.');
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
            ->where('integration_keys.public_id', $made['id'])->value('last_called_at'), 'A refused call is not a call of the key.');
    }

    public function test_a_revoked_key_and_a_key_past_its_end_are_refused_at_once(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View], [Permission::ReportsPersonalDataExport]);
        $revoked = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $ending = $this->makeKey($admin['headers'], ['system.integrationKey.view', 'members.person.list'], ['endsAt' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($revoked['key']))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($ending['key']))->assertStatus(200);

        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], headers: $admin['headers'])->assertStatus(204);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($revoked['key']))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->travel(61)->minutes();
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($ending['key']))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $this->assertSame(2, array_sum($this->badCredentials()));
    }

    public function test_a_replaced_keys_old_text_stops_at_once_and_the_new_one_works(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);

        $replaced = $this->callOperation('POST', '/api/v1/integrationKeys/'.$made['id'].'/replacements', headers: $admin['headers']);

        $replaced->assertStatus(201)->assertJsonPath('integrationKey.id', $made['id']);
        $new = (string) $replaced->json('key');
        $this->assertNotSame($made['key'], $new);
        $this->assertSame(KeyText::parse($made['key'])?->shortId, KeyText::parse($new)?->shortId, 'The key keeps its short id.');
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($made['key']))->assertStatus(401);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($new))->assertStatus(200);
        $this->assertSame(1, $this->entries($made['id'], 'updated'));
        $changes = (string) DB::table('audit_entries')->where('record_kind', 'integrationKey')->where('record_public_id', $made['id'])->where('action', 'updated')->value('changes');
        $this->assertStringContainsString('{"field": "secretHash", "auditClass": "secret"}', $changes, 'The trail says the secret changed.');
        $this->assertStringNotContainsString((string) KeyText::parse($new)?->secretHash(), $changes, 'And never what it is.');
    }

    public function test_a_key_alone_never_reaches_an_operation_that_needs_a_person(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $as = $this->withKey($made['key']);

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $as)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'By a key', 'permissions' => ['system.integrationKey.view']], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$made['id'], ['name' => 'Renamed by a key'], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull(DB::table('integration_keys')->where('public_id', $made['id'])->value('revoked_at'));
    }

    public function test_a_stated_address_is_believed_from_a_frontends_key_and_from_no_other(): void
    {
        $admin = $this->admin(apart: [Permission::SystemCallerAddressState]);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state']);
        $general = $this->makeKey($admin['headers'], ['system.integrationKey.view']);
        $target = $this->makeKey($admin['headers'], ['system.job.view']);
        $stated = '198.51.100.23';

        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'Through the frontend'],
            [...$admin['headers'], ...$this->withKey($frontend['key']), 'MH-Caller-Address' => $stated])->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'Through another key'],
            [...$admin['headers'], ...$this->withKey($general['key']), 'MH-Caller-Address' => $stated])->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$target['id'], ['name' => 'With no key'],
            [...$admin['headers'], 'MH-Caller-Address' => $stated])->assertStatus(200);

        $entries = DB::table('audit_entries')->where('record_kind', 'integrationKey')->where('record_public_id', $target['id'])->where('action', 'updated')
            ->orderBy('sequence')->get(['stated_address', 'connection_address', 'address_vouched_by', 'vouching_integration_key_id', 'actor_person_id'])
            ->map(static fn (object $row): array => (array) $row)->all();
        $this->assertSame([
            ['stated_address' => $stated, 'connection_address' => $this->address, 'address_vouched_by' => 'frontendKey', 'vouching_integration_key_id' => $frontend['id'], 'actor_person_id' => $admin['personId']],
            ['stated_address' => null, 'connection_address' => $this->address, 'address_vouched_by' => 'none', 'vouching_integration_key_id' => null, 'actor_person_id' => $admin['personId']],
            ['stated_address' => null, 'connection_address' => $this->address, 'address_vouched_by' => 'none', 'vouching_integration_key_id' => null, 'actor_person_id' => $admin['personId']],
        ], $entries);
    }

    public function test_a_frontends_key_alone_reaches_only_what_the_public_can(): void
    {
        $admin = $this->admin(apart: [Permission::SystemCallerAddressState]);
        $frontend = $this->makeKey($admin['headers'], ['system.callerAddress.state']);

        $this->callOperation('GET', '/api/v1/integrationKeys', headers: $this->withKey($frontend['key']))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/health', headers: $this->withKey($frontend['key']))->assertStatus(200);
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
            ->where('kind', SecurityEventKind::BadCredential->value)->where('subject', $prefix)->pluck('count');

        return array_values(array_map(static fn (mixed $count): int => (int) $count, $counts->all()));
    }
}
