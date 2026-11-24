<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\HookName;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;

/**
 * The operations listIntegrationKeys, readIntegrationKey, changeIntegrationKey, revokeIntegrationKey and
 * replaceIntegrationKey (docs/design.md API-22, INT-14, SEC-29, SEC-10): each answers as it declares; an
 * id that names no key, another person's included, is not found; a change is audited and changes only
 * what was sent; revoking is one step, announced once; a revoked key stays readable and is never changed
 * or given a new value.
 */
final class KeyRecordOperationsTest extends IntegrationKeysTestCase
{
    public function test_a_key_is_read_and_an_id_that_names_no_key_is_not_found_whoever_it_names(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 600]);
        $person = $this->app->make(PersonFixture::class)->person();

        $read = $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers']);

        $read->assertStatus(200)->assertJsonPath('id', $made['id'])->assertJsonPath('heartbeatIntervalSeconds', 600)->assertJsonPath('quiet', false)->assertJsonPath('type', 'general');
        $this->assertSame(['id', 'etag', 'publicId', 'name', 'permissions', 'expiresAt', 'madeBy', 'createdAt', 'lastUsedAt', 'heartbeatIntervalSeconds', 'quiet', 'revokedAt', 'state', 'type', 'permissionsHeld', 'outlivesMaker', 'readsPersonalData', 'unusualUses', 'firstParty', 'clientId', 'clientName', 'clientVersion', 'allowedNetworks', 'hardware'], array_keys((array) $read->json()));
        $unknown = $this->callOperation('GET', '/api/v1/integrationKeys/'.$this->ids->next()->value, headers: $admin['headers'])->assertStatus(404);
        $someone = $this->callOperation('GET', '/api/v1/integrationKeys/'.$person->public_id, headers: $admin['headers'])->assertStatus(404);
        $maker = $this->callOperation('GET', '/api/v1/integrationKeys/'.$admin['personId'], headers: $admin['headers'])->assertStatus(404);
        $this->assertSame($unknown->json('error'), $someone->json('error'), 'Another person\'s id is answered as one that does not exist.');
        $this->assertSame($unknown->json('error'), $maker->json('error'));
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$person->public_id, ['name' => 'No'], $this->withTagOf('/api/v1/integrationKeys/'.$person->public_id, $admin['headers']))->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$person->public_id, headers: $this->withTagOf('/api/v1/integrationKeys/'.$person->public_id, $admin['headers']))->assertStatus(404);
        $this->callOperation('POST', '/api/v1/integrationKeys/'.$person->public_id.'/replace', headers: $admin['headers'])->assertStatus(404);
    }

    public function test_a_change_is_audited_and_changes_only_what_was_sent(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 600]);
        $path = '/api/v1/integrationKeys/'.$made['id'];

        $this->callOperation('PATCH', $path, ['name' => 'Renamed'], $this->withTagOf($path, $admin['headers']))
            ->assertStatus(200)->assertJsonPath('name', 'Renamed')->assertJsonPath('heartbeatIntervalSeconds', 600)->assertJsonPath('permissions', ['system.job.view', 'system.scheduledJob.view']);
        $this->callOperation('PATCH', $path, ['heartbeatIntervalSeconds' => null], $this->withTagOf($path, $admin['headers']))
            ->assertStatus(200)->assertJsonPath('name', 'Renamed')->assertJsonPath('heartbeatIntervalSeconds', null);
        $this->callOperation('PATCH', $path, ['heartbeatIntervalSeconds' => 120], $this->withTagOf($path, $admin['headers']))->assertStatus(200)->assertJsonPath('heartbeatIntervalSeconds', 120);

        $this->assertSame(3, $this->entries($made['id'], 'updated'));
        $this->assertSame([], $this->announced(HookName::IntegrationKeyRevoked));
    }

    public function test_an_empty_change_an_undeclared_field_and_a_changed_permission_are_refused(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $path = '/api/v1/integrationKeys/'.$made['id'];

        $this->callOperation('PATCH', $path, [], $this->withTagOf($path, $admin['headers']))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', $path, ['name' => 'Wider', 'permissions' => ['system.integrationKey.view']], $this->withTagOf($path, $admin['headers']))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['permissions.0']]]);
        $this->callOperation('PATCH', $path, ['name' => ''], $this->withTagOf($path, $admin['headers']))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->callOperation('POST', $path.'/replace', ['key' => 'mine'], $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('DELETE', $path, ['now' => true], $this->withTagOf($path, $admin['headers']))->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame(0, $this->entries($made['id'], 'updated'));
    }

    public function test_revoking_is_one_step_announced_once_and_a_revoked_key_is_read_but_never_changed_or_replaced(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $path = '/api/v1/integrationKeys/'.$made['id'];

        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $admin['headers']))->assertStatus(200);
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $admin['headers']))->assertStatus(200);

        $this->assertSame([['integrationKeyId' => $made['id'], 'madeByPersonId' => $admin['personId']]], $this->announced(HookName::IntegrationKeyRevoked));
        $this->assertSame(1, $this->entries($made['id'], 'updated'));
        $read = $this->callOperation('GET', $path, headers: $admin['headers'])->assertStatus(200);
        $this->assertNotNull($read->json('revokedAt'));
        $this->callOperation('PATCH', $path, ['name' => 'Back'], $this->withTagOf($path, $admin['headers']))->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', $path.'/replace', headers: $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame(1, $this->entries($made['id'], 'updated'));
    }

    public function test_revoking_and_replacing_ask_for_their_reauthentications(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $path = '/api/v1/integrationKeys/'.$made['id'];
        $this->reauthentications->given = false;
        $this->reauthentications->asked = [];

        $this->callOperation('POST', $path.'/replace', headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $admin['headers']))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame([['recent', 'replaceIntegrationKey', [$made['id']]], ['recent', 'revokeIntegrationKey', [$made['id']]]],
            array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked));
        $this->assertNull(DB::table('integration_keys')->where('public_id', $made['id'])->value('revoked_at'));
    }

    public function test_the_list_pages_the_newest_first_and_filters_by_revoked_and_by_quiet(): void
    {
        $admin = $this->admin();
        $this->travelTo(now()->startOfMinute());
        $quiet = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 60]);
        $calling = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 3600]);
        $revoked = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$revoked['id'], $admin['headers']))->assertStatus(200);
        $this->travel(5)->minutes();

        $all = $this->ids($admin['headers'], ['limit' => 200]);
        $this->assertSame([$revoked['id'], $calling['id'], $quiet['id']], array_values(array_intersect($all, [$quiet['id'], $calling['id'], $revoked['id']])), 'The newest first.');
        $this->assertContains($revoked['id'], $this->ids($admin['headers'], ['revoked' => 'true', 'limit' => 200]));
        $this->assertNotContains($revoked['id'], $this->ids($admin['headers'], ['revoked' => 'false', 'limit' => 200]));
        $quietIds = $this->ids($admin['headers'], ['quiet' => 'true', 'limit' => 200]);
        $this->assertContains($quiet['id'], $quietIds);
        $this->assertNotContains($calling['id'], $quietIds);
        $this->assertNotContains($revoked['id'], $quietIds);
        $this->assertContains($calling['id'], $this->ids($admin['headers'], ['quiet' => 'false', 'limit' => 200]));
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$quiet['id'], headers: $admin['headers'])->assertJsonPath('quiet', true);

        $first = $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $admin['headers'])->assertStatus(200);
        $next = (string) $first->json('nextCursor');
        $this->assertNotSame('', $next);
        $second = $this->callOperation('GET', '/api/v1/integrationKeys?limit=1&cursor='.urlencode($next), headers: $admin['headers'])->assertStatus(200);
        $this->assertNotSame($first->json('items.0.id'), $second->json('items.0.id'));
        $this->callOperation('GET', '/api/v1/integrationKeys?quiet=yes', headers: $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['quiet']]]);
        $this->callOperation('GET', '/api/v1/integrationKeys?owner=me', headers: $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['owner']]]);
    }

    public function test_the_operations_refuse_what_their_declarations_refuse(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $member = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();
        $path = '/api/v1/integrationKeys/'.$made['id'];

        foreach ([['GET', '/api/v1/integrationKeys', null], ['GET', $path, null], ['PATCH', $path, ['name' => 'No']], ['DELETE', $path, null], ['POST', $path.'/replacements', null]] as [$method, $uri, $body]) {
            $this->callOperation($method, $uri, $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
            $this->callOperation($method, $uri, $body, $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            // A personal token is shut out of replacing a key, which makes one, and is its person elsewhere.
            $this->callOperation($method, $uri, $body, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', $method === 'POST' ? 'scopeExcludes' : 'permissionMissing');
        }
    }

    /**
     * The ids of the keys a list gives.
     *
     * @param  array<string, string>  $as  The headers of the caller who lists.
     * @param  array<string, string|int>  $query  The query.
     * @return list<string>
     */
    private function ids(array $as, array $query): array
    {
        $items = $this->callOperation('GET', '/api/v1/integrationKeys?'.http_build_query($query), headers: $as)->assertStatus(200)->json('items');
        $this->assertIsArray($items);

        return array_values(array_map(static fn (array $item): string => (string) $item['id'], $items));
    }
}
