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
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Who a key's maker is, and what that gives the key (docs/design.md PRM-12, API-22, R71, R72): a key
 * given chosen permissions holds only what its maker's roles still give, and nothing while the maker is
 * suspended, while a frontend's key keeps its shape and is still listed as having outlived its maker;
 * a replacement is held to the rules of making the
 * key, makes the replacer its maker and is announced; the revoked hook names the maker; and revoking,
 * replacing and changing decide from the key read again under their lock, not from a copy read before.
 */
final class KeyMakersTest extends IntegrationKeysTestCase
{
    public function test_revoke_replace_and_change_decide_from_the_key_read_again_under_their_lock(): void
    {
        $admin = $this->admin();
        $made = $this->makeKey($admin['headers'], ['system.job.view']);
        $keys = $this->app->make(IntegrationKeyService::class);
        $stale = $keys->find($made['id']);
        $this->assertInstanceOf(IntegrationKey::class, $stale);

        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $admin['headers'])->assertStatus(204);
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
        $maker = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View], [Permission::ReportsPersonalDataExport]);
        $made = $this->makeKey($maker['headers'], ['members.person.list'], ['endsAt' => now()->addDays(10)->utc()->format('Y-m-d\TH:i:s\Z')]);
        $systemOnly = $this->admin();
        $withoutExport = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::View]);
        $path = '/api/v1/integrationKeys/'.$made['id'].'/replacements';

        $this->callOperation('POST', $path, headers: $systemOnly['headers'])->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->callOperation('POST', $path, headers: $withoutExport['headers'])->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');

        $this->assertNotNull($this->app->make(IntegrationKeyVerifier::class)->verify($made['key'], $this->address), 'The key keeps its text.');
        $this->assertSame(0, $this->entries($made['id'], 'updated'));
        $this->assertSame([], $this->announced(HookName::IntegrationKeyReplaced));
    }

    public function test_a_replacement_makes_the_replacer_the_maker_and_is_announced(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.job.view']);
        $other = $this->admin();

        $replaced = $this->callOperation('POST', '/api/v1/integrationKeys/'.$made['id'].'/replacements', headers: $other['headers']);

        $replaced->assertStatus(201)->assertJsonPath('integrationKey.madeByPersonId', $other['personId'])->assertJsonPath('integrationKey.permissions', ['system.job.view']);
        $this->assertSame([['integrationKeyId' => $made['id'], 'readsPersonalData' => false, 'madeByPersonId' => $other['personId']]], $this->announced(HookName::IntegrationKeyReplaced));
    }

    public function test_the_revoked_hook_names_the_keys_maker_and_not_who_revoked_it(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.job.view']);
        $other = $this->admin();

        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$made['id'], headers: $other['headers'])->assertStatus(204);

        $this->assertSame([['integrationKeyId' => $made['id'], 'madeByPersonId' => $maker['personId']]], $this->announced(HookName::IntegrationKeyRevoked));
    }

    public function test_a_general_key_holds_only_what_its_makers_roles_still_give(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.integrationKey.view']);
        $grants = $this->app->make(RoleGrantService::class);
        $suspensions = $this->app->make(Suspensions::class);
        $by = $this->callers->admin()['person'];
        $key = $this->app->make(IntegrationKeyService::class)->find($made['id']);
        $this->assertInstanceOf(IntegrationKey::class, $key);

        $this->assertKeyReaches($made['key'], true);
        $this->assertTrue($grants->end($maker['grant'], null));
        $this->assertKeyReaches($made['key'], false); // The role ended.
        $this->assertContains($made['id'], $this->outliving());
        $again = $grants->give($maker['person'], $maker['role'], now()->addHour()->toDateTimeImmutable(), null);
        $this->assertInstanceOf(RoleGrant::class, $again);
        $this->assertKeyReaches($made['key'], true); // The role given back.
        $this->assertNotContains($made['id'], $this->outliving());

        $this->travel(61)->minutes();
        $this->assertKeyReaches($made['key'], false); // The holding is past its end.
        $this->assertInstanceOf(RoleGrant::class, $grants->give($maker['person'], $maker['role'], null, null));
        $this->assertKeyReaches($made['key'], true);

        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($maker['person'], 'A test of suspension', $by));
        $this->assertKeyReaches($made['key'], false); // The maker is suspended.
        $this->assertTrue($suspensions->reinstate($maker['person'], $by));
        $this->assertKeyReaches($made['key'], true); // The maker reinstated.
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))
            ->assertStatus(200)->assertJsonPath('permissions', ['system.integrationKey.view']);
    }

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
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($maker['grant'], null));
        $this->assertSame([Permission::SystemCallerAddressState], $holds->heldBy($id), 'Its maker\'s role ended.');
        $this->assertContains($made['id'], $this->outliving(), 'It is listed to be replaced once its maker\'s role ended.');
        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($maker['person'], 'A test of suspension', $by));
        $this->assertSame([Permission::SystemCallerAddressState], $holds->heldBy($id), 'Its maker suspended.');
        $this->assertContains($made['id'], $this->outliving(), 'It goes on working, and is listed for a system admin to replace.');

        $this->assertTrue($suspensions->reinstate($maker['person'], $by));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($maker['person'], $maker['role'], null, null));
        $this->assertNotContains($made['id'], $this->outliving(), 'It leaves the list once its maker holds it all again.');
    }

    public function test_a_key_whose_maker_was_merged_holds_what_the_person_kept_holds_and_names_them(): void
    {
        $maker = $this->admin();
        $made = $this->makeKey($maker['headers'], ['system.integrationKey.view']);
        $kept = $this->callers->admin()['person'];

        $merged = $this->app->make(PersonMerger::class)->merge($kept, $maker['person'], $maker['person']);
        $this->assertInstanceOf(Person::class, $merged, $merged instanceof Refusal ? $merged->devMessage : '');

        $this->assertKeyReaches($made['key'], true);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], headers: $this->withKey($made['key']))
            ->assertStatus(200)->assertJsonPath('madeByPersonId', $kept->public_id);
        $this->assertNotContains($made['id'], $this->outliving());
    }

    public function test_making_a_key_whose_permissions_fit_no_kind_throws(): void
    {
        $keys = $this->app->make(IntegrationKeyService::class);
        $before = DB::table('integration_keys')->count();

        try {
            $keys->make('Mixed', [Permission::SystemCallerAddressState, Permission::SystemJobView], null, null, $this->ids->next());
            $this->fail('A key that fits no kind is never stored.');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame($before, DB::table('integration_keys')->count());
        $this->assertInstanceOf(MadeKey::class, $keys->make('Frontend', [Permission::SystemCallerAddressState], null, null, $this->ids->next()));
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
     * The ids of the live keys whose maker no longer gives them all they were given.
     *
     * @return list<string>
     */
    private function outliving(): array
    {
        return array_map(static fn (IntegrationKey $key): string => $key->public_id, $this->app->make(IntegrationKeyService::class)->outlivingTheirMaker());
    }
}
