<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who a key's maker is, and what that gives the key (docs/design.md PRM-12, API-22, R71, R72): a key
 * keeps what it was given whatever becomes of its maker, a role ended or past its end or a suspension, and
 * is listed as having outlived its maker while the maker does not hold it all, a frontend's key as well;
 * a key that can no longer be used has outlived nobody, and the list's filter reads only the keys the
 * other filters leave, each maker once; a key past its end is not replaced; the maker is named as a
 * person summary only to a caller who may see their name;
 * a replacement is held to the rules of making the
 * key, makes the replacer its maker and is announced; the revoked hook names the maker; and revoking,
 * replacing and changing decide from the key read again under their lock, not from a copy read before.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class KeyMakersTest extends IntegrationKeysTestCase
{
    /** @var ?array<string, string> The headers of the admin who reads the list of keys that outlived their maker. */
    private ?array $viewer = null;

    #[Group('slow')]
    public function test_a_key_that_can_no_longer_be_used_has_outlived_nobody(): void
    {
        $maker = $this->admin();
        $revoked = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $ending = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view'], ['expiresAt' => now()->addDays(2)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $working = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($maker['grant'], ActedBy::system()));
        $this->assertSame([$working['id'], $ending['id'], $revoked['id']], array_values(array_intersect($this->outliving(), [$revoked['id'], $ending['id'], $working['id']])));

        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$revoked['id'], $this->viewer ?? []))->assertStatus(200);
        $this->travel(3)->days();
        $this->viewer = null;

        $this->assertSame([$working['id']], array_values(array_intersect($this->outliving(), [$revoked['id'], $ending['id'], $working['id']])));
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$revoked['id'], headers: $this->viewer ?? [])->assertStatus(200)
            ->assertJsonPath('state', 'revoked')->assertJsonPath('outlivesMaker', false);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$ending['id'], headers: $this->viewer ?? [])->assertStatus(200)
            ->assertJsonPath('state', 'ended')->assertJsonPath('outlivesMaker', false);
        $notOutliving = $this->callOperation('GET', '/api/v1/integrationKeys?outlivesMaker=false&limit=200', headers: $this->viewer ?? [])->json('items.*.id');
        $this->assertContains($revoked['id'], $notOutliving);
        $this->assertContains($ending['id'], $notOutliving);
        $this->assertNotContains($working['id'], $notOutliving);
    }

    #[Group('slow')]
    public function test_the_filter_reads_each_maker_once_and_only_the_keys_the_other_filters_leave(): void
    {
        $this->travelTo(now());
        $maker = $this->admin();
        $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($maker['grant'], ActedBy::system()));
        $this->outliving();
        $oneKey = $this->statementsOf('/api/v1/integrationKeys?outlivesMaker=true&limit=200');
        $again = $this->app->make(RoleGrantService::class)->give($maker['person'], $maker['role'], null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $again);
        $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($again, ActedBy::system()));
        $this->outliving();

        $this->assertSame($oneKey, $this->statementsOf('/api/v1/integrationKeys?outlivesMaker=true&limit=200'), 'Three keys of one maker read the maker as one key does.');
        $this->assertSame(
            $this->statementsOf('/api/v1/integrationKeys?revoked=true&limit=200') + 1,
            $this->statementsOf('/api/v1/integrationKeys?revoked=true&outlivesMaker=false&limit=200'),
            'Among revoked keys the filter reads no key and no maker beyond the keys the other filters leave.',
        );
    }

    public function test_revoke_replace_and_change_decide_from_the_key_read_again_under_their_lock(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $keys = $this->app->make(IntegrationKeyService::class);
        $stale = $keys->find($made['id']);
        $this->assertInstanceOf(IntegrationKey::class, $stale);

        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$made['id'], $admin['headers']))->assertStatus(200);
        $keys->revoke($stale);
        $replaced = $keys->replace($stale, $admin['person']->publicId());
        $changed = $keys->change($stale, 'Renamed late', false, null);

        $this->assertCount(1, $this->announced(HookName::IntegrationKeyRevoked), 'A second revoke of a copy read before announces nothing.');
        $this->assertInstanceOf(Refusal::class, $replaced);
        $this->assertSame('notFound', $replaced->codeText());
        $this->assertInstanceOf(Refusal::class, $changed);
        $this->assertSame('notFound', $changed->codeText());
        $this->assertSame([], $this->announced(HookName::IntegrationKeyReplaced));
        $this->assertSame(1, $this->entries($made['id'], 'updated'), 'Only the one revoke wrote.');
    }

    public function test_a_replacement_is_refused_to_an_admin_who_could_not_have_made_the_key(): void
    {
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View], [Permission::ReportsReportRunExportPersonalData]);
        $made = $this->makeKey($maker['headers'], ['members.person.identify', 'members.personList.view'], ['expiresAt' => now()->addDays(10)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $systemOnly = $this->admin();
        $withoutExport = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View]);
        $path = '/api/v1/integrationKeys/'.$made['id'].'/replace';

        $this->callOperation('POST', $path, headers: $systemOnly['headers'])->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->callOperation('POST', $path, headers: $withoutExport['headers'])->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');

        $this->assertNotNull($this->app->make(IntegrationKeyVerifier::class)->verify($made['key'], $this->address, null), 'The key keeps its text.');
        $this->assertSame(0, $this->entries($made['id'], 'updated'));
        $this->assertSame([], $this->announced(HookName::IntegrationKeyReplaced));
    }

    public function test_a_key_past_its_end_is_not_replaced(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view'], ['expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $key = $this->app->make(IntegrationKeyService::class)->find($made['id']);
        $this->assertInstanceOf(IntegrationKey::class, $key);
        $this->travel(2)->days();
        $other = $this->admin();

        $this->callOperation('POST', '/api/v1/integrationKeys/'.$made['id'].'/replace', headers: $other['headers'])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $late = $this->app->make(IntegrationKeyService::class)->replace($key, $other['person']->publicId());

        $this->assertInstanceOf(Refusal::class, $late, 'Decided again under the lock.');
        $this->assertSame('notFound', $late->codeText());
        $this->assertSame(0, $this->entries($made['id'], 'updated'));
        $this->assertSame([], $this->announced(HookName::IntegrationKeyReplaced));
    }

    public function test_a_replacement_makes_the_replacer_the_maker_and_is_announced(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $other = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View]);

        $replaced = $this->callOperation('POST', '/api/v1/integrationKeys/'.$made['id'].'/replace', headers: $other['headers']);

        $replaced->assertStatus(201)->assertJsonPath('integrationKey.madeBy', ['id' => $other['personId'], 'name' => $other['person']->display_name])->assertJsonPath('integrationKey.permissions', ['system.job.view', 'system.scheduledJob.view']);
        $this->assertSame([['integrationKeyId' => $made['id'], 'readsPersonalData' => false, 'madeByPersonId' => $other['personId']]], $this->announced(HookName::IntegrationKeyReplaced));
    }

    public function test_the_revoked_hook_names_the_keys_maker_and_not_who_revoked_it(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $other = $this->admin();

        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$made['id'], $other['headers']))->assertStatus(200);

        $this->assertSame([['integrationKeyId' => $made['id'], 'madeByPersonId' => $maker['personId']]], $this->announced(HookName::IntegrationKeyRevoked));
    }

    #[Group('slow')]
    public function test_a_general_key_keeps_what_it_was_given_whatever_its_maker_holds_and_is_listed_while_they_do_not_hold_it(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.integrationKey.view']);
        $grants = $this->app->make(RoleGrantService::class);
        $suspensions = $this->app->make(Suspensions::class);
        $by = $this->callers->admin()['person'];

        $this->assertKeyReaches($made['key'], true);
        $this->assertNotContains($made['id'], $this->outliving());
        $this->assertTrue($grants->end($maker['grant'], ActedBy::system()));
        $this->assertKeyReaches($made['key'], true); // The role ended.
        $this->assertContains($made['id'], $this->outliving());
        $again = $grants->give($maker['person'], $maker['role'], now()->addHour()->toDateTimeImmutable(), ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $again);
        $this->assertNotContains($made['id'], $this->outliving(), 'The role given back.');

        $this->travel(61)->minutes();
        $this->viewer = null;
        $this->assertKeyReaches($made['key'], true); // The holding is past its end.
        $this->assertContains($made['id'], $this->outliving());
        $this->assertInstanceOf(RoleGrant::class, $grants->give($maker['person'], $maker['role'], null, ActedBy::system()));

        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($maker['person'], 'A test of suspension', ActedBy::person($by)));
        $this->assertKeyReaches($made['key'], true); // The maker is suspended.
        $this->assertContains($made['id'], $this->outliving());
        $this->assertTrue($suspensions->reinstate($maker['person'], ActedBy::person($by)));
        $this->assertNotContains($made['id'], $this->outliving(), 'The maker reinstated.');
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))
            ->assertStatus(200)->assertJsonPath('permissions', ['system.integrationKey.view']);
    }

    #[Group('slow')]
    public function test_a_frontends_key_keeps_its_shape_whatever_its_maker_holds_and_is_listed_while_they_do_not_hold_it(): void
    {
        $maker = $this->admin(apart: [Permission::SystemCallerAddressState]);
        $made = $this->makeKey($maker['headers'], ['system.callerAddress.state']);
        $id = $this->app->make(IntegrationKeyService::class)->find($made['id'])?->publicId();
        $this->assertInstanceOf(PublicId::class, $id);
        $holds = $this->app->make(KeyPermissions::class);
        $suspensions = $this->app->make(Suspensions::class);
        $by = $this->callers->admin()['person'];

        $this->assertNotContains($made['id'], $this->outliving(), 'Its maker holds what it was given.');
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($maker['grant'], ActedBy::system()));
        $this->assertSame([Permission::SystemCallerAddressState], $holds->heldBy($id), 'Its maker\'s role ended.');
        $this->assertContains($made['id'], $this->outliving(), 'It is listed to be replaced once its maker\'s role ended.');
        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($maker['person'], 'A test of suspension', ActedBy::person($by)));
        $this->assertSame([Permission::SystemCallerAddressState], $holds->heldBy($id), 'Its maker suspended.');
        $this->assertContains($made['id'], $this->outliving(), 'It goes on working, and is listed for a system admin to replace.');

        $this->assertTrue($suspensions->reinstate($maker['person'], ActedBy::person($by)));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($maker['person'], $maker['role'], null, ActedBy::system()));
        $this->assertNotContains($made['id'], $this->outliving(), 'It leaves the list once its maker holds it all again.');
    }

    public function test_a_key_whose_maker_was_merged_is_judged_by_the_person_kept_and_names_them_to_a_caller_who_may_see_names(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.integrationKey.view']);
        $kept = $this->callers->admin()['person'];

        $merged = $this->app->make(PersonMerger::class)->merge($kept, $maker['person'], $maker['person']);
        $this->assertInstanceOf(Person::class, $merged, $merged instanceof Refusal ? $merged->devMessage : '');

        $this->assertKeyReaches($made['key'], true);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))
            ->assertStatus(200)->assertJsonPath('madeBy', null);
        $viewer = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View]);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $viewer['headers'])
            ->assertStatus(200)->assertJsonPath('madeBy', ['id' => $kept->public_id, 'name' => $kept->display_name]);
        $this->assertNotContains($made['id'], $this->outliving());
    }

    public function test_making_a_key_whose_permissions_fit_no_type_throws(): void
    {
        $keys = $this->app->make(IntegrationKeyService::class);
        $before = DB::table('integration_keys')->count();

        try {
            $keys->make('Mixed', [Permission::SystemCallerAddressState, Permission::SystemJobView, Permission::SystemScheduledJobView], null, null, $this->ids->next());
            $this->fail('A key that fits no type is never stored.');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame($before, DB::table('integration_keys')->count());
        $this->assertInstanceOf(MadeKey::class, $keys->make('Frontend', [Permission::SystemCallerAddressState], null, null, $this->ids->next()));
    }

    /**
     * How many statements one call of the list makes, after the same call once before, so that what a
     * first call stamps is not counted.
     *
     * @param  string  $uri  The path and query.
     */
    private function statementsOf(string $uri): int
    {
        $this->callOperation('GET', $uri, headers: $this->viewer ?? [])->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $uri, headers: $this->viewer ?? [])->assertStatus(200);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * Call the list of keys with a key alone, and say whether it was let in.
     *
     * @param  string  $key  The key's text.
     * @param  bool  $reaches  Whether it should be.
     */
    private function assertKeyReaches(string $key, bool $reaches): void
    {
        $response = $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($key));
        if ($reaches) {
            $response->assertStatus(200);

            return;
        }
        $response->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * The ids of the keys the list gives as having outlived their maker, as a system admin reads them.
     *
     * @return list<string>
     */
    private function outliving(): array
    {
        $this->viewer ??= $this->admin()['headers'];
        $response = $this->callOperation('GET', '/api/v1/integrationKeys?outlivesMaker=true&limit=200', headers: $this->viewer);
        $response->assertStatus(200);
        /** @var list<array{id: string}> $items */
        $items = $response->json('items');

        return array_map(static fn (array $item): string => $item['id'], $items);
    }
}
