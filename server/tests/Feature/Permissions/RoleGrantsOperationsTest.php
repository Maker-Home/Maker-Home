<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Database\CountsStatements;

/**
 * The operations on the roles given to people and what a person may do: listRoleGrants, grantRole, changeRoleGrant,
 * endRoleGrant and listPersonPermissions, through the whole API layer and the real permission function (PRM-4, PRM-6,
 * PRM-7, PRM-8, PRM-11, SEC-10).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
final class RoleGrantsOperationsTest extends PermissionsTestCase
{
    use CountsStatements;

    public function test_give_role_gives_it_at_once_audited_and_names_who_gave_it(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);
        $person = $this->person();
        $personAs = $this->signedIn($person);
        $role = $this->role([Permission::MembersPersonListView]);
        $endsAt = CarbonImmutable::now()->addWeek()->startOfSecond();
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions', headers: $personAs)->assertStatus(200)->assertJsonPath('items', []);

        $response = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/roleGrants', ['roleId' => $role->public_id, 'endsAt' => $endsAt->format('Y-m-d\TH:i:sP')], $as);

        $response->assertStatus(201)
            ->assertJsonPath('person', ['id' => $person->public_id, 'name' => $person->display_name])
            ->assertJsonPath('role', ['id' => $role->public_id, 'name' => $role->name])
            ->assertJsonPath('grantedByPersonId', $admin->public_id)
            ->assertJsonPath('grantedBy.name', $admin->display_name)
            ->assertJsonPath('grantedByIntegrationKey', null)
            ->assertJsonPath('endsAt', $endsAt->utc()->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('lastUsedAt', null)
            ->assertJsonPath('limit', null);
        $this->assertSame(['id', 'etag', 'person', 'role', 'grantedByPersonId', 'grantedByIntegrationKey', 'grantedAt', 'endsAt', 'lastUsedAt', 'limit', 'status', 'unmetNeeds', 'stopsOn', 'grantedBy', 'stopsOnCertifications'], array_keys((array) $response->json()));
        $entry = DB::table('audit_entries')->where('record_type', 'roleGrant')->where('record_public_id', $response->json('id'))->first();
        $this->assertNotNull($entry);
        $this->assertSame($admin->public_id, $entry->actor_person_id);
        $this->assertSame('grantRole', $entry->operation_id);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions', headers: $personAs)->assertStatus(200)
            ->assertJsonPath('items.0', ['permission' => Permission::MembersPersonListView->value, 'roles' => [['id' => $role->public_id, 'name' => $role->name]], 'certifications' => [], 'limitedTo' => [], 'grantedInGoodStanding' => false]);
    }

    public function test_give_role_refuses_one_s_own_roles_an_unknown_role_and_an_end_already_past(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);
        $role = $this->role();
        $person = $this->person();

        $this->callOperation('POST', '/api/v1/people/'.$admin->public_id.'/roleGrants', ['roleId' => $role->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/roleGrants', ['roleId' => $this->ids->next()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/roleGrants', ['roleId' => $role->public_id, 'endsAt' => CarbonImmutable::now()->subMinute()->format('Y-m-d\TH:i:sP')], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsAt']]]);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/roleGrants', ['roleId' => $role->public_id, 'reason' => 'x'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/people/'.$this->ids->next()->value.'/roleGrants', ['roleId' => $role->public_id], $as)->assertStatus(404);
        $refused = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/roleGrants', ['roleId' => $role->public_id], $this->signedIn($this->person()))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(Permission::SystemGlobalAdmin->value, $refused->json('error.permission'), 'A refused person is told which permission was missing.');
        $this->assertSame(['code', 'message', 'devMessage', 'fields', 'permission'], array_keys((array) $refused->json('error')));
        $own = $this->callOperation('POST', '/api/v1/people/'.$admin->public_id.'/roleGrants', ['roleId' => $role->public_id], $as)->assertStatus(422);
        $this->assertSame(['code', 'message', 'devMessage', 'fields'], array_keys((array) $own->json('error')), 'No other refusal names a permission.');

        $this->assertSame(0, DB::table('role_grants')->where('person_id', $person->id)->count());
    }

    public function test_list_given_roles_lists_every_holding_that_counts_now_and_one_role_s_if_asked(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role();
        $first = $this->grantRoleTo($this->person(), $role);
        $second = $this->grantRoleTo($this->person(), $role);
        $ended = $this->grantRoleTo($this->person(), $role, CarbonImmutable::now()->addMinute());
        $this->travelTo(CarbonImmutable::now()->addMinutes(2));

        $items = (array) $this->callOperation('GET', '/api/v1/roleGrants?roleId='.$role->public_id, headers: $as)->assertStatus(200)->json('items');

        $this->assertSame([$first->public_id, $second->public_id], array_column($items, 'id'));
        $this->assertNotContains($ended->public_id, array_column($items, 'id'));
        $this->callOperation('GET', '/api/v1/roleGrants?roleId='.$this->ids->next()->value, headers: $as)->assertStatus(200)->assertJsonPath('items', []);
        // Without a role named, every page is read: the run's database holds the holdings of every test before this one.
        $listed = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/roleGrants?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $listed = [...$listed, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $this->assertContains($first->public_id, $listed);
        $this->callOperation('GET', '/api/v1/roleGrants?personId=x', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
    }

    public function test_a_person_reading_a_role_an_admin_gave_them_is_told_who_gave_it(): void
    {
        $admin = $this->admin();
        $person = $this->person();
        $role = $this->role([Permission::EventsSessionView]);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/roleGrants', ['roleId' => $role->public_id], $this->signedIn($admin))->assertStatus(201);

        $own = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person))->assertStatus(200);
        $byAdmin = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($admin))->assertStatus(200);

        $this->assertSame([$admin->public_id], array_column((array) $own->json('roles'), 'grantedByPersonId'), 'Who gave a role is named to every reader of it, its holder included.');
        $this->assertSame([$admin->public_id], array_column((array) $byAdmin->json('roles'), 'grantedByPersonId'));
    }

    public function test_a_person_reads_their_own_roles_and_permissions_and_another_person_s_are_refused(): void
    {
        $person = $this->person();
        $role = $this->role([Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingCreate]);
        $grant = $this->grantRoleTo($person, $role);
        $other = $this->person();
        $this->grantRoleTo($other, $this->role());
        $as = $this->signedIn($person);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('roles.0.id', $grant->public_id)->assertJsonPath('roles.0.grantedByPersonId', null)->assertJsonCount(1, 'roles');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.*.permission', ['certifications.certification.view', 'certifications.certificationHolding.create', 'certifications.certificationHolding.view'])->assertJsonPath('items.0.roles.0.id', $role->public_id);
        $notTheirs = $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $as)->assertStatus(403);
        $this->assertSame($this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value, headers: $as)->assertStatus(403)->getContent(), $notTheirs->getContent());

        foreach (['permissions'] as $list) {
            $notTheirs = $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/'.$list, headers: $as)->assertStatus(403);
            $missing = $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value.'/'.$list, headers: $as)->assertStatus(403);
            $this->assertSame($missing->getContent(), $notTheirs->getContent());
            $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/'.$list.'?all=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['all']]]);
        }
        $admin = $this->signedIn($this->admin());
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $admin)->assertStatus(200)->assertJsonCount(1, 'roles');
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/permissions', headers: $admin)->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_change_given_role_sets_or_takes_away_an_end(): void
    {
        $as = $this->signedIn($this->admin());
        $person = $this->person();
        $grant = $this->grantRoleTo($person, $this->role());
        $endsAt = CarbonImmutable::now()->addDays(3)->startOfSecond();
        $path = '/api/v1/people/'.$person->public_id.'/roleGrants/'.$grant->public_id;

        $this->callOperation('PATCH', $path, ['endsAt' => $endsAt->format('Y-m-d\TH:i:sP')], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('endsAt', $endsAt->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->callOperation('PATCH', $path, ['endsAt' => null], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('endsAt', null);
        $this->callOperation('PATCH', $path, [], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsAt']]]);
        $this->callOperation('PATCH', $path, ['endsAt' => null, 'roleId' => $grant->public_id], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['roleId']]]);
        $this->assertSame(['created', 'updated', 'updated'], DB::table('audit_entries')->where('record_type', 'roleGrant')->where('record_public_id', $grant->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_a_holding_is_found_only_under_its_own_person(): void
    {
        $as = $this->signedIn($this->admin());
        $person = $this->person();
        $other = $this->person();
        $grant = $this->grantRoleTo($person, $this->role());
        $this->grantRoleTo($other, $this->role());

        $underOther = $this->callOperation('PATCH', '/api/v1/people/'.$other->public_id.'/roleGrants/'.$grant->public_id, ['endsAt' => null], $this->withTagOf('/api/v1/people/'.$other->public_id, $as))->assertStatus(404);
        $missing = $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id.'/roleGrants/'.$this->ids->next()->value, ['endsAt' => null], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/people/'.$other->public_id.'/roleGrants/'.$grant->public_id, headers: $as)->assertStatus(404);

        $this->assertSame($missing->getContent(), $underOther->getContent());
        $this->assertNull($this->stored(RoleGrant::class)->findOrFail($grant->id)->ends_at);
    }

    public function test_end_given_role_ends_it_now_and_the_person_loses_what_it_gave(): void
    {
        $as = $this->signedIn($this->admin());
        $person = $this->person();
        $grant = $this->grantRoleTo($person, $this->role([Permission::SystemRoleView]));
        $personAs = $this->signedIn($person);
        $path = '/api/v1/people/'.$person->public_id.'/roleGrants/'.$grant->public_id;
        $this->callOperation('GET', '/api/v1/roles', headers: $personAs)->assertStatus(200);

        $this->callOperation('DELETE', $path.'?now=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['now']]]);
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204)->assertContent('');

        $this->callOperation('GET', '/api/v1/roles', headers: $personAs)->assertStatus(403);
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(404);
        $this->assertNotNull($this->stored(RoleGrant::class)->findOrFail($grant->id)->ends_at);
    }

    public function test_nobody_changes_or_ends_their_own_role(): void
    {
        $admin = $this->admin();
        $as = $this->signedIn($admin);
        $grant = $this->grantRoleTo($admin, $this->role());
        $path = '/api/v1/people/'.$admin->public_id.'/roleGrants/'.$grant->public_id;

        $this->callOperation('PATCH', $path, ['endsAt' => CarbonImmutable::now()->addDay()->format('Y-m-d\TH:i:sP')], $this->withTagOf('/api/v1/people/'.$admin->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');

        $this->assertNull($this->stored(RoleGrant::class)->findOrFail($grant->id)->ends_at);
    }

    #[Group('slow')]
    public function test_an_admin_whose_own_role_ends_cannot_end_the_last_lasting_system_admin(): void
    {
        $admin = $this->admin();
        $limited = $this->person();
        $limitedAs = $this->signedIn($limited);
        $this->withOnlyAdmin($admin, function () use ($admin, $limited, $limitedAs): void {
            $roleKeys = DB::table('role_permissions')->where('permission', Permission::SystemGlobalAdmin->value)->pluck('role_id')->all();
            $grant = $this->stored(RoleGrant::class)->where('person_id', $admin->id)->whereIn('role_id', $roleKeys)->whereNull('ends_at')->firstOrFail();
            $path = '/api/v1/people/'.$admin->public_id.'/roleGrants/'.$grant->public_id;
            $this->grantRoleTo($limited, $this->stored(Role::class)->findOrFail($grant->role_id), CarbonImmutable::now()->addDay());

            $this->callOperation('DELETE', $path, headers: $limitedAs)->assertStatus(409)->assertJsonPath('error.code', 'lastSystemAdmin');
            $this->callOperation('PATCH', $path, ['endsAt' => CarbonImmutable::now()->addDay()->format('Y-m-d\TH:i:sP')], $this->withTagOf('/api/v1/people/'.$admin->public_id, $limitedAs))->assertStatus(409)->assertJsonPath('error.code', 'lastSystemAdmin');
            $this->assertNull($grant->fresh()?->ends_at);
        });
    }

    public function test_give_role_answers_a_role_held_already_only_when_it_ends_as_asked(): void
    {
        $as = $this->signedIn($this->admin());
        $person = $this->person();
        $role = $this->role();
        $endsAt = CarbonImmutable::now()->addWeek()->startOfSecond();
        $path = '/api/v1/people/'.$person->public_id.'/roleGrants';
        $first = $this->callOperation('POST', $path, ['roleId' => $role->public_id, 'endsAt' => $endsAt->format('Y-m-d\TH:i:sP')], $as)->assertStatus(201);

        $this->callOperation('POST', $path, ['roleId' => $role->public_id, 'endsAt' => $endsAt->format('Y-m-d\TH:i:sP')], $as)->assertStatus(201)->assertJsonPath('id', $first->json('id'));
        $this->callOperation('POST', $path, ['roleId' => $role->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'roleAlreadyHeld');
        $this->callOperation('POST', $path, ['roleId' => $role->public_id, 'endsAt' => $endsAt->subDay()->format('Y-m-d\TH:i:sP')], $as)->assertStatus(409)->assertJsonPath('error.code', 'roleAlreadyHeld');

        $this->assertSame(1, DB::table('role_grants')->where('person_id', $person->id)->count());
        $this->assertEquals($endsAt, $this->stored(RoleGrant::class)->where('person_id', $person->id)->firstOrFail()->ends_at);
    }

    public function test_a_payer_another_adult_and_a_guardian_are_refused_another_person_s_roles(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian, 'minor' => $child] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(12));
        foreach ([$adult, $minor, $child] as $subject) {
            $this->grantRoleTo($subject, $this->role([Permission::EventsSessionView]));
        }
        $cases = ['payer' => [$payer, $adult], 'householdAdult' => [$adult, $payer], 'guardian' => [$guardian, $child], 'payer of a young person' => [$payer, $minor]];

        foreach ($cases as $name => [$caller, $subject]) {
            $as = $this->signedIn($caller);
            // The relationship shows the person's record, and never the roles on it, which are theirs alone.
            $this->callOperation('GET', '/api/v1/people/'.$subject->public_id, headers: $as)->assertStatus(200)->assertJsonMissingPath('roles');
            foreach (['permissions'] as $list) {
                $theirs = $this->callOperation('GET', '/api/v1/people/'.$subject->public_id.'/'.$list, headers: $as)->assertStatus(403);
                $missing = $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value.'/'.$list, headers: $as)->assertStatus(403);
                $this->assertSame($missing->getContent(), $theirs->getContent(), "{$name}: {$list}");
            }
        }
    }

    public function test_a_caller_who_may_read_holdings_and_not_people_is_told_of_every_holding_and_not_given_another_persons_page(): void
    {
        $role = $this->role([Permission::SystemRoleView]);
        $viewer = $this->person();
        $own = $this->grantRoleTo($viewer, $role);
        $other = $this->person();
        $theirs = $this->grantRoleTo($other, $role);
        $as = $this->signedIn($viewer);

        $listed = array_column((array) $this->callOperation('GET', '/api/v1/roleGrants?roleId='.$role->public_id, headers: $as)->assertStatus(200)->json('items'), 'id');
        $holders = (array) $this->callOperation('GET', '/api/v1/permissions/'.Permission::SystemRoleView->value.'/holders?limit=200', headers: $as)->assertStatus(200)->json('items');

        $this->assertEqualsCanonicalizing([$own->public_id, $theirs->public_id], $listed, 'A holding is read by its own permission.');
        $this->assertContains($other->public_id, array_column(array_column($holders, 'person'), 'id'));
        foreach ($holders as $holder) {
            $isViewer = $holder['person']['id'] === $viewer->public_id;
            $this->assertSame($isViewer ? ['id', 'etag', 'name', 'photoUrl'] : ['id', 'etag', 'name'], array_keys((array) $holder['person']), 'A person is named whole or not at all, with the address of their picture only where the caller sees it.');
        }
        $this->callOperation('GET', '/api/v1/people/'.$viewer->public_id, headers: $as)->assertStatus(200)->assertJsonPath('roles.0.id', $own->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$viewer->public_id.'/permissions', headers: $as)->assertStatus(200)->assertJsonPath('items.0.permission', Permission::SystemRoleView->value);
        $notShown = $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $as)->assertStatus(403);
        $this->assertSame($this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value, headers: $as)->assertStatus(403)->getContent(), $notShown->getContent());
        foreach (['permissions'] as $list) {
            $notShown = $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/'.$list, headers: $as)->assertStatus(403);
            $missing = $this->callOperation('GET', '/api/v1/people/'.$this->ids->next()->value.'/'.$list, headers: $as)->assertStatus(403);
            $this->assertSame($missing->getContent(), $notShown->getContent(), $list);
        }
    }

    public function test_a_caller_who_may_read_holdings_and_not_people_pages_through_every_holding(): void
    {
        $role = $this->role([Permission::SystemRoleView]);
        $viewer = $this->person();
        $this->grantRoleTo($viewer, $role);
        for ($others = 0; $others < 3; $others++) {
            $this->grantRoleTo($this->person(), $role);
        }
        $as = $this->signedIn($viewer);

        $given = $this->callOperation('GET', '/api/v1/roleGrants?limit=1&roleId='.$role->public_id, headers: $as)->assertStatus(200);
        $holders = $this->callOperation('GET', '/api/v1/permissions/'.Permission::SystemRoleView->value.'/holders?limit=1', headers: $as)->assertStatus(200);
        $everyone = $this->callOperation('GET', '/api/v1/roleGrants?limit=1&roleId='.$role->public_id, headers: $this->signedIn($this->admin()))->assertStatus(200);

        $this->assertCount(1, (array) $given->json('items'));
        $this->assertIsString($given->json('nextCursor'), 'A page is left: every holding is read by the list\'s own permission.');
        $this->assertIsString($holders->json('nextCursor'));
        $this->assertSame(array_column((array) $everyone->json('items'), 'id'), array_column((array) $given->json('items'), 'id'), 'The same first page as a caller who sees every person.');
    }

    public function test_a_person_who_does_not_exist_is_answered_not_found_before_input_and_one_who_does_is_answered_on_input(): void
    {
        $this->callOperation('POST', '/api/v1/people/'.$this->ids->next()->value.'/roleGrants', ['roleId' => 'not an id'], $this->signedIn($this->admin()))->assertStatus(404);
        $this->callOperation('POST', '/api/v1/people/'.$this->person()->public_id.'/roleGrants', ['roleId' => 'not an id'], $this->signedIn($this->admin()))->assertStatus(400);
    }

    public function test_a_page_of_four_holdings_of_a_role_costs_the_statements_of_one(): void
    {
        $as = $this->signedIn($this->admin());
        $role = $this->role([Permission::CertificationsCertificationView]);
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/roleGrants?roleId='.$role->public_id, headers: $as)->assertStatus(200);
        $this->grantRoleTo($this->person(), $role);
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(1, 3) as $more) {
            $this->grantRoleTo($this->person(), $role);
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four holdings, each of a person of its own, cost what one does.');
    }

    public function test_a_page_of_a_persons_permissions_from_four_roles_costs_the_statements_of_one(): void
    {
        $person = $this->person();
        $as = $this->signedIn($this->admin());
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions', headers: $as)->assertStatus(200);
        $this->grantRoleTo($person, $this->role([Permission::CertificationsCertificationView]));
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach ([Permission::EventsProgramView, Permission::MembersPersonListView, Permission::AccessToolView] as $permission) {
            $this->grantRoleTo($person, $this->role([$permission]));
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four permissions, each given by a role of its own, cost what one does.');
    }
}
