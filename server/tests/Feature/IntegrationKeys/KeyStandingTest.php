<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\MigrationWindow;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a key stands, as its answer says (docs/design.md PRM-8, PRM-12, API-22, R71): whether it is
 * accepted now, what it holds now, whether it has outlived its maker and whether it reads personal data,
 * each worked out by the server when asked; and the list filtered by the last two, which gives the report
 * of who may do what its lists of keys. A working key keeps what it was given whatever becomes of its
 * maker: losing a role or one permission, being suspended, or no longer being on file. Each of those marks
 * it as having outlived its maker, in its answer, the list and the report, and nothing else does; a key
 * revoked or past its end holds nothing and is refused.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class KeyStandingTest extends IntegrationKeysTestCase
{
    /** @var ?array<string, string> The headers of the admin who reads the mark in each place. */
    private ?array $viewer = null;

    public function test_a_key_is_working_then_ended_and_a_revoked_one_is_revoked_and_neither_holds_anything(): void
    {
        $admin = $this->admin();
        $ending = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['expiresAt' => now()->addMinutes(2)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $revoked = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$revoked['id'], $admin['headers']))->assertStatus(200);

        $this->read($admin['headers'], $ending['id'])->assertJsonPath('state', 'working')->assertJsonPath('permissionsHeld', ['system.job.view', 'system.scheduledJob.view'])
            ->assertJsonPath('outlivesMaker', false)->assertJsonPath('readsPersonalData', false);
        $this->read($admin['headers'], $revoked['id'])->assertJsonPath('state', 'revoked')->assertJsonPath('permissionsHeld', []);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->withKey($revoked['key']))->assertStatus(401);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->withKey($ending['key']))->assertStatus(200);
        $this->travel(3)->minutes();
        $this->read($admin['headers'], $ending['id'])->assertJsonPath('state', 'ended')->assertJsonPath('permissionsHeld', []);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->withKey($ending['key']))->assertStatus(401);
    }

    public function test_a_general_key_whose_maker_lost_one_permission_keeps_it_and_has_outlived_its_maker(): void
    {
        $maker = $this->admin(apart: [Permission::ReportsReportRunExportPersonalData]);
        $members = $this->secondRole($maker['person'], [Area::Members->value => Level::View]);
        $made = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view', 'members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view'], ['expiresAt' => now()->addDays(10)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $this->read($maker['headers'], $made['id'])->assertJsonPath('outlivesMaker', false)->assertJsonPath('readsPersonalData', true);

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($members, ActedBy::system()));

        $this->read($maker['headers'], $made['id'])->assertJsonPath('state', 'working')->assertJsonPath('permissionsHeld', ['system.job.view', 'system.scheduledJob.view', 'members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view'])
            ->assertJsonPath('outlivesMaker', true)->assertJsonPath('readsPersonalData', true);
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $this->withKey($made['key']))->assertStatus(200);
        $this->assertMarked($made['id'], true);
    }

    public function test_a_general_key_whose_makers_only_role_ended_keeps_what_it_was_given_and_only_it_is_marked(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.integrationKey.view']);
        $kept = $this->admin();
        $beside = $this->makeKey($kept['headers'], ['system.integrationKey.view']);

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($maker['grant'], ActedBy::system()));

        $this->assertKeyReaches($made['key']);
        $this->read($kept['headers'], $made['id'])->assertJsonPath('state', 'working')->assertJsonPath('permissionsHeld', ['system.integrationKey.view']);
        $this->assertMarked($made['id'], true);
        $this->assertMarked($beside['id'], false);
    }

    public function test_a_general_key_whose_maker_is_suspended_keeps_what_it_was_given_and_has_outlived_its_maker(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.integrationKey.view']);
        $other = $this->admin();

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($maker['person'], 'A test of suspension', ActedBy::person($other['person'])));

        $this->assertKeyReaches($made['key']);
        $this->read($other['headers'], $made['id'])->assertJsonPath('state', 'working')->assertJsonPath('permissionsHeld', ['system.integrationKey.view'])->assertJsonPath('outlivesMaker', true);
        $this->assertMarked($made['id'], true);
        $this->assertTrue($this->app->make(Suspensions::class)->reinstate($maker['person'], ActedBy::person($other['person'])));
        $this->assertMarked($made['id'], false);
    }

    public function test_a_general_key_whose_maker_is_gone_keeps_what_it_was_given_and_has_outlived_its_maker(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.integrationKey.view']);
        $other = $this->admin();
        $gone = $this->ids->next()->value;
        $this->viewer = $this->admin([Area::System->value => Level::Manage, Area::Reports->value => Level::View])['headers'];
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($made, $gone): void {
                DB::table('integration_keys')->where('public_id', $made['id'])->update(['made_by_person' => $gone]);
            });

            $this->assertKeyReaches($made['key']);
            $this->read($other['headers'], $made['id'])->assertJsonPath('state', 'working')->assertJsonPath('permissionsHeld', ['system.integrationKey.view'])->assertJsonPath('madeBy', null);
            $this->assertMarked($made['id'], true);
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_frontends_key_whose_makers_role_ended_works_holds_its_shape_and_has_outlived_its_maker(): void
    {
        $maker = $this->admin(apart: [Permission::SystemCallerAddressState]);
        $made = $this->makeKey($maker['headers'], ['system.callerAddress.state']);
        $other = $this->admin();

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($maker['grant'], ActedBy::system()));

        $this->read($other['headers'], $made['id'])->assertJsonPath('state', 'working')->assertJsonPath('permissionsHeld', ['system.callerAddress.state'])
            ->assertJsonPath('outlivesMaker', true)->assertJsonPath('readsPersonalData', false)->assertJsonPath('type', 'frontend');
    }

    #[Group('slow')]
    public function test_the_list_is_filtered_by_reading_personal_data_and_by_having_outlived_the_maker(): void
    {
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View], [Permission::ReportsReportRunExportPersonalData]);
        $personal = $this->makeKey($maker['headers'], ['members.person.identify', 'members.personList.view'], ['expiresAt' => now()->addDays(10)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $plain = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $leaving = $this->admin();
        $orphan = $this->makeKey($leaving['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($leaving['grant'], ActedBy::system()));

        $reads = $this->ids($maker['headers'], ['readsPersonalData' => 'true']);
        $readsNot = $this->ids($maker['headers'], ['readsPersonalData' => 'false']);
        $outlives = $this->ids($maker['headers'], ['outlivesMaker' => 'true']);
        $outlivesNot = $this->ids($maker['headers'], ['outlivesMaker' => 'false']);

        $this->assertSame([[$personal['id']], [$orphan['id'], $plain['id']]], [array_values(array_intersect($reads, [$personal['id'], $plain['id'], $orphan['id']])), array_values(array_intersect($readsNot, [$plain['id'], $orphan['id'], $personal['id']]))]);
        $this->assertNotContains($personal['id'], $readsNot);
        $this->assertContains($orphan['id'], $outlives);
        $this->assertNotContains($plain['id'], $outlives);
        $this->assertContains($plain['id'], $outlivesNot);
        $this->assertNotContains($orphan['id'], $outlivesNot);
        $this->assertSame([$orphan['id']], array_values(array_intersect($this->ids($maker['headers'], ['outlivesMaker' => 'true', 'readsPersonalData' => 'false']), [$personal['id'], $plain['id'], $orphan['id']])));
        $this->callOperation('GET', '/api/v1/integrationKeys?outlivesMaker=maybe', headers: $maker['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['outlivesMaker']]]);
        $this->callOperation('GET', '/api/v1/integrationKeys?readsPersonalData=1x', headers: $maker['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['readsPersonalData']]]);
    }

    /**
     * Read a key through the operation.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $id  The key's id.
     * @return TestResponse<Response>
     */
    private function read(array $as, string $id): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/integrationKeys/'.$id, headers: $as)->assertStatus(200);
    }

    /**
     * Call the list of keys with a key alone, and see it let in.
     *
     * @param  string  $key  The key's text.
     */
    private function assertKeyReaches(string $key): void
    {
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($key))->assertStatus(200);
    }

    /**
     * See a key marked, or not, as having outlived its maker in each place the mark is read: its answer,
     * the list kept to the keys that outlived their maker, and the report of keys under the same filter.
     *
     * @param  string  $id  The key's id.
     * @param  bool  $marked  Whether it has outlived its maker.
     */
    private function assertMarked(string $id, bool $marked): void
    {
        $viewer = $this->viewer ??= $this->admin([Area::System->value => Level::Manage, Area::Reports->value => Level::View])['headers'];
        $name = $this->read($viewer, $id)->assertJsonPath('outlivesMaker', $marked)->json('name');
        $this->assertSame($marked, in_array($id, $this->ids($viewer, ['outlivesMaker' => 'true']), true), 'The list kept to the keys that outlived their maker.');
        $run = $this->callOperation('POST', '/api/v1/reports/integrationKeyList/runs', ['parameters' => ['outlivesMaker' => 'true']], $viewer)->assertStatus(202)->assertJsonPath('state', 'done');
        $names = array_map(static fn (array $row): mixed => array_column((array) $row['cells'], 'value', 'column')['name'] ?? null, array_values((array) $run->json('result.rows')));
        $this->assertSame($marked, in_array($name, $names, true), 'The report of keys that outlived their maker.');
    }

    /**
     * Give a person a second role of this test's own, every area at none but those named.
     *
     * @param  Person  $person  The person.
     * @param  array<string, Level>  $levels  Area value to level.
     */
    private function secondRole(Person $person, array $levels): RoleGrant
    {
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($all), []));
        $grant = $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * The ids of the keys a list gives, the newest first.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, string>  $query  The filters.
     * @return list<string>
     */
    private function ids(array $as, array $query): array
    {
        $items = $this->callOperation('GET', '/api/v1/integrationKeys?'.http_build_query([...$query, 'limit' => 200]), headers: $as)->assertStatus(200)->json('items');
        $this->assertIsArray($items);

        return array_values(array_map(static fn (array $item): string => (string) $item['id'], $items));
    }
}
