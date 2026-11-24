<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\ChangeCertificationRequest;
use App\Http\Requests\Certifications\GrantCertificationRequest;
use App\Http\Requests\Roles\ChangeRoleRequest;
use App\Http\Requests\Roles\CreateRoleRequest;
use App\Http\Requests\Roles\ListGivenRolesRequest;
use App\Http\Requests\Roles\PreviewRoleNeedsRequest;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleNeededCertification;
use App\Services\Memberships\MembershipDays;
use App\Support\Permissions\HoldingLimit;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Certifications\CarriedPermissions;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Setting what a role needs, and what the answers say of it (docs/design.md PRM-7, PRM-8, CERT-8):
 * createRole and changeRole take the certifications whole, only from a holder of the global admin
 * permission with a reauthentication, in the role's trail, and refuse one deleted or never made; the
 * preview names who would stop; the list of holdings keeps to those a need stops and says what each
 * lacks and when one due stops; a holding names the roles of its holder that need it, to a caller who
 * may see roles; a certification a role needs is not deleted, only a system admin changes how long it
 * lasts or whether it is granted by hand, and nobody grants or renews it for themselves.
 */
final class RoleNeedsOperationsTest extends RoleNeedsTestCase
{
    use CarriedPermissions;

    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [CreateRoleRequest::class, ChangeRoleRequest::class, PreviewRoleNeedsRequest::class, ListGivenRolesRequest::class, ChangeCertificationRequest::class, GrantCertificationRequest::class];
    }

    public function test_a_system_admin_sets_what_a_role_needs_whole_in_the_role_s_trail(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $first = $this->carrying([]);
        $second = $this->carrying([]);

        $made = $this->callOperation('POST', '/api/v1/roles', ['name' => 'Treasurer '.bin2hex(random_bytes(3)), 'levels' => $this->noLevels(), 'permissionsApart' => [], 'needsCertifications' => [$first->public_id]], $as)
            ->assertStatus(201)->assertJsonPath('needsCertifications', [['certificationId' => $first->public_id, 'name' => $first->name]]);
        $path = '/api/v1/roles/'.$made->json('id');
        $need = $this->stored(RoleNeededCertification::class)->where('certification_id', $first->id)->sole();
        $entry = DB::table('audit_entries')->where('record_public_id', $need->public_id)->sole();
        $this->assertSame('created', $entry->action);
        $this->assertStringContainsString((string) $made->json('id'), (string) $entry->changes, 'The entry names the role.');

        $this->callOperation('PATCH', $path, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($path, $as))
            ->assertStatus(200)->assertJsonPath('needsCertifications.0.certificationId', $first->public_id);
        $this->callOperation('PATCH', $path, ['needsCertifications' => [$second->public_id, $first->public_id]], $this->withTagOf($path, $as))
            ->assertStatus(200)->assertJsonPath('needsCertifications', [['certificationId' => $first->public_id, 'name' => $first->name], ['certificationId' => $second->public_id, 'name' => $second->name]]);
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(2, 'needsCertifications');
        $this->callOperation('PATCH', $path, ['needsCertifications' => [$second->public_id]], $this->withTagOf($path, $as))
            ->assertStatus(200)->assertJsonPath('needsCertifications', [['certificationId' => $second->public_id, 'name' => $second->name]]);
        $this->assertSame(['created', 'deleted'], DB::table('audit_entries')->where('record_public_id', $need->public_id)->orderBy('sequence')->pluck('action')->all(), 'Taking a need away is in the trail too.');
    }

    public function test_only_a_holder_of_the_global_admin_permission_sets_or_previews_what_a_role_needs(): void
    {
        [, $viewer] = $this->signedIn([Permission::SystemRoleView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], []);
        $path = '/api/v1/roles/'.$role->public_id;
        $needed = $this->carrying([]);

        $this->callOperation('POST', '/api/v1/roles', ['name' => 'Nope', 'levels' => $this->noLevels(), 'permissionsApart' => [], 'needsCertifications' => [$needed->public_id]], $viewer)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemGlobalAdmin->value);
        $this->callOperation('PATCH', $path, ['needsCertifications' => [$needed->public_id]], $this->withTagOf($path, $viewer))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $path.'/previewNeeds', ['needsCertifications' => [$needed->public_id]], $viewer)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(RoleNeededCertification::class)->where('role_id', $role->id)->count());
    }

    public function test_a_certification_deleted_or_never_made_is_refused_naming_the_field(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], []);
        $path = '/api/v1/roles/'.$role->public_id;
        $kept = $this->carrying([]);
        $deleted = $this->carrying([]);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$deleted->public_id, headers: $this->withTagOf('/api/v1/certifications/'.$deleted->public_id, $as))->assertStatus(200);

        foreach (['deleted' => $deleted->public_id, 'never made' => 'Zz9Zz9Zz9Zz9Zz9Zz9Zz9Z'] as $what => $id) {
            $refused = $this->callOperation('PATCH', $path, ['needsCertifications' => [$kept->public_id, $id]], $this->withTagOf($path, $as))
                ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
            $this->assertSame(['needsCertifications.1' => 'There is no such certification.'], ApiTestCase::withoutTags($refused->json('error.fields')), "One {$what} is named by its field.");
            $this->callOperation('POST', $path.'/previewNeeds', ['needsCertifications' => [$id]], $as)
                ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
            $this->assertSame(0, $this->stored(RoleNeededCertification::class)->where('role_id', $role->id)->count(), "One {$what} sets nothing.");
        }
    }

    public function test_the_preview_names_each_holder_who_would_stop_and_none_for_a_role_with_the_global_admin_permission(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $needed = $this->carrying([]);
        $holds = $this->people->person();
        $lacks = $this->people->person();
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], []);
        $this->giveRole($holds, $role);
        $this->giveRole($lacks, $role);
        $this->grantTo($holds, $needed);
        $admins = $this->roleNeeding([Permission::SystemGlobalAdmin], []);
        $this->giveRole($lacks, $admins);

        $this->callOperation('POST', '/api/v1/roles/'.$role->public_id.'/previewNeeds', ['needsCertifications' => [$needed->public_id]], $as)
            ->assertStatus(200)->assertJsonPath('stopping', [['id' => $lacks->public_id, 'name' => $lacks->display_name]]);
        $this->callOperation('POST', '/api/v1/roles/'.$admins->public_id.'/previewNeeds', ['needsCertifications' => [$needed->public_id]], $as)
            ->assertStatus(200)->assertJsonPath('stopping', []);
        $this->assertSame(0, $this->stored(RoleNeededCertification::class)->where('role_id', $role->id)->count(), 'A preview writes nothing.');
    }

    public function test_the_list_of_holdings_keeps_to_those_a_need_stops_and_says_what_each_lacks_and_when_one_due_stops(): void
    {
        $start = now()->toImmutable();
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $needed = $this->expiring();
        $counts = $this->people->person();
        $stopped = $this->people->person();
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]);
        $counting = $this->giveRole($counts, $role);
        $stopping = $this->giveRole($stopped, $role);
        $this->grantTo($counts, $needed);
        $this->revoke($this->grantTo($stopped, $needed));
        $list = '/api/v1/givenRoles?roleId='.$role->public_id;
        $today = new \DateTimeImmutable($this->app->make(MembershipDays::class)->today());

        $this->callOperation('GET', $list, headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.id', $counting->public_id)->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.status', 'counting')->assertJsonPath('items.0.unmetNeeds', [])->assertJsonPath('items.0.stopsOn', null);
        $this->callOperation('GET', $list.'&status=stopped', headers: $as)->assertStatus(200)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $stopping->public_id)->assertJsonPath('items.0.status', 'stopped')
            ->assertJsonPath('items.0.unmetNeeds', [['certificationId' => $needed->public_id, 'name' => $needed->name, 'since' => $today->format('Y-m-d'), 'reason' => 'revoked']]);

        $this->travelTo($start->addDays(self::VALIDITY_DAYS - 2));
        $this->callOperation('GET', $list, headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.stopsOn', $today->modify('+'.self::VALIDITY_DAYS.' days')->format('Y-m-d'));
    }

    public function test_a_system_admin_s_role_kept_working_shows_what_it_lacks_and_counts(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $needed = $this->carrying([]);
        $holder = $this->people->person();
        $role = $this->roleNeeding([Permission::SystemGlobalAdmin], [$needed]);
        $this->giveRole($holder, $role);

        $this->callOperation('GET', '/api/v1/givenRoles?roleId='.$role->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.status', 'counting')
            ->assertJsonPath('items.0.unmetNeeds', [['certificationId' => $needed->public_id, 'name' => $needed->name, 'since' => null, 'reason' => 'neverHeld']]);
        $this->callOperation('GET', '/api/v1/givenRoles?roleId='.$role->public_id.'&status=stopped', headers: $as)->assertStatus(200)->assertJsonCount(0, 'items');
    }

    public function test_a_holding_names_the_roles_of_its_holder_that_need_it(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $needed = $this->carrying([]);
        $holder = $this->people->person();
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]);
        $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]);
        $this->giveRole($holder, $role);
        $holding = $this->grantTo($holder, $needed);
        $plain = $this->grantTo($holder, $this->carrying([]));

        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$holding->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('neededBy', [['roleId' => $role->public_id, 'name' => $role->name]]);
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$plain->public_id, headers: $as)->assertStatus(200)->assertJsonPath('neededBy', []);

        [, $steward] = $this->signedIn([Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $path = '/api/v1/certificationHoldings/'.$holding->public_id;
        $tag = $this->callOperation('GET', $path, headers: $steward)->assertStatus(200)->assertJsonMissingPath('neededBy')->json('etag');
        $this->setNeeds($role, []);
        $this->assertSame($tag, $this->callOperation('GET', $path, headers: $steward)->json('etag'), 'A caller who may not see roles is not told which roles of the holder need it, and its tag does not move with them.');
    }

    public function test_nobody_grants_or_renews_for_themselves_a_certification_a_role_of_theirs_needs_and_another_who_may_grant_does(): void
    {
        $start = now()->toImmutable();
        $areaId = $this->app->make(AreaFixture::class)->area()->id;
        $needed = $this->carrying([], area: $this->stored(Area::class)->where('public_id', $areaId)->sole(), validityDays: self::VALIDITY_DAYS);
        [$steward] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->giveWithin($steward, [Permission::CertificationsCertificationHoldingCreate], new HoldingLimit(HoldingLimitType::Area, $areaId));
        $this->giveRole($steward, $this->roleNeeding([Permission::AccessAreaView], [$needed]));
        [$other] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::CertificationsCertificationHoldingCreate]);
        // Personal tokens, each as its person, so the calls outlast the days the test moves on.
        $asSteward = $this->callers->withPersonalToken($steward)['headers'];
        $asOther = $this->callers->withPersonalToken($other)['headers'];

        $this->grantHolding($asSteward, $steward, $needed)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')
            ->assertJsonPath('error.message', "You can't grant yourself {$needed->name}: a role you hold needs it. Another person who may grant it can.");
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $steward->id)->where('certification_id', $needed->id)->count(), 'Nothing is granted.');
        $this->grantHolding($asOther, $steward, $needed)->assertStatus(200);
        $this->assertTrue($this->answers()->forOperation($this->callerNow($steward), Permission::AccessAreaView), 'Granted by another, the role works again.');

        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($steward), Permission::AccessAreaView), 'Expired, the role stops.');
        $this->grantHolding($asSteward, $steward, $needed)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame(1, $this->grantsOf($steward, $needed), 'Their own renewal is refused.');
        $this->grantHolding($asOther, $steward, $needed)->assertStatus(200);
        $this->assertSame(2, $this->grantsOf($steward, $needed), 'Another renews it.');
        $this->assertTrue($this->answers()->forOperation($this->callerNow($steward), Permission::AccessAreaView));
    }

    public function test_a_key_does_not_grant_its_maker_a_certification_a_role_of_the_maker_s_needs(): void
    {
        $made = $this->key([Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $maker = $this->makerOf($made);
        $needed = $this->carrying([]);
        $this->giveRole($maker, $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]));

        $this->grantHolding(KeysAlone::headers($made), $maker, $needed)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->grantHolding(KeysAlone::headers($made), $this->people->person(), $needed)->assertStatus(200);
    }

    public function test_only_a_system_admin_switches_granting_by_hand_for_a_certification_a_role_needs(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        [, $steward] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $needed = $this->carrying([]);
        $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]);
        $path = '/api/v1/certifications/'.$needed->public_id;
        $this->callOperation('PATCH', $path, ['grantedByHand' => false], $this->withTagOf($path, $as))->assertStatus(200);

        $this->callOperation('PATCH', $path, ['grantedByHand' => true], $this->withTagOf($path, $steward))->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemGlobalAdmin->value);
        $this->assertFalse($this->stored(Certification::class)->whereKey($needed->id)->sole()->granted_by_hand);
        $this->callOperation('PATCH', $path, ['grantedByHand' => true], $this->withTagOf($path, $as))->assertStatus(200);
        $this->assertTrue($this->stored(Certification::class)->whereKey($needed->id)->sole()->granted_by_hand);
    }

    public function test_a_certification_a_role_needs_is_not_deleted_and_only_a_system_admin_changes_how_long_it_lasts(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        [, $steward] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $needed = $this->expiring();
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]);
        $path = '/api/v1/certifications/'.$needed->public_id;

        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $as))->assertStatus(422)
            ->assertJsonPath('error.code', 'certificationInUse')
            ->assertJsonPath('error.message', "{$needed->name} is needed by the role {$role->name}. Remove it there first.");
        $this->callOperation('PATCH', $path, ['validityDays' => 1], $this->withTagOf($path, $steward))->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemGlobalAdmin->value)
            ->assertJsonPath('error.message', "Only a system admin can change how long {$needed->name} lasts, or how it is earned, because a role needs it.");
        $this->assertSame(self::VALIDITY_DAYS, $this->stored(Certification::class)->whereKey($needed->id)->sole()->validity_days);
        $this->callOperation('PATCH', $path, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($path, $steward))->assertStatus(200);
        $this->callOperation('PATCH', $path, ['validityDays' => self::VALIDITY_DAYS * 2], $this->withTagOf($path, $as))->assertStatus(200);

        $this->setNeeds($role, []);
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $as))->assertStatus(200);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('certification_id', $needed->id)->count());
    }

    /**
     * Grant a certification by hand through the operation.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What.
     * @return TestResponse<Response>
     */
    private function grantHolding(array $as, Person $person, Certification $certification): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id, 'note' => 'Checked one to one.'], $as);
    }

    /**
     * How many grants a person has of a certification.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function grantsOf(Person $person, Certification $certification): int
    {
        return $this->stored(CertificationGrant::class)->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->select('id'))->count();
    }

    /**
     * Every area's level at none, as the body sends it.
     *
     * @return array<string, string>
     */
    private function noLevels(): array
    {
        return ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'];
    }
}
