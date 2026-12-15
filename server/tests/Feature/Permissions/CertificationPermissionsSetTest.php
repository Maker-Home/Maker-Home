<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Permissions\GrantedWithin;
use App\Http\Requests\Certifications\ChangeCertificationRequest;
use App\Http\Requests\Certifications\PreviewCertificationPermissionsRequest;
use App\Http\Requests\Certifications\SetCertificationPermissionsRequest;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Areas\Areas;
use App\Services\Certifications\CertificationPermissions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Programs\Programs;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\LimitedGrant;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use App\Support\Sessions\AreaDetails;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * Setting what a certification carries (docs/design.md PRM-3, PRM-5, PRM-7, CERT-1, SEC-59, AUD-1): only a
 * holder of the global admin permission, a person or an integration key, sets it, whole, behind a recent
 * reauthentication, and the holders hold it at their next call. A certification never carries the global
 * admin permission, reaches its program only as a program's instructor certification and its area only
 * where it is managed from one, and nobody raises one they hold. Its preview counts the holders and what
 * they would gain and lose, and writes nothing. Of a certification that carries permissions, how long it
 * lasts and how it is earned are a system admin's alone: an area's steward still changes its name.
 */
final class CertificationPermissionsSetTest extends CertificationSourcesTestCase
{
    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [SetCertificationPermissionsRequest::class, PreviewCertificationPermissionsRequest::class, ChangeCertificationRequest::class];
    }

    public function test_a_system_admin_sets_its_permissions_and_each_reach_and_the_holders_follow_at_their_next_call(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $area = $this->area();
        $certification = $this->carrying([], null, $area);
        $this->programTaughtBy($certification);
        [$holder] = $this->signedIn();
        $this->grantTo($holder, $certification);
        // One no relationship gives, so only what the certification carries gives it.
        $seen = Permission::MembersPersonListView;

        $response = $this->set($certification, [$seen, Permission::MembersPersonChangeSignInAddress], 'everywhere', $as)->assertStatus(200);
        $this->assertEqualsCanonicalizing([$seen->value, Permission::MembersPersonChangeSignInAddress->value], $response->json('permissions'));
        $this->assertSame('everywhere', $response->json('permissionsWithin'));
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), $seen), 'The holder holds it at the next call.');
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonChangeSignInAddress), 'And one of account recovery.');
        $read = $this->callOperation('GET', '/api/v1/certifications/'.$certification->public_id, headers: $as)->assertStatus(200);
        $this->assertContains($seen->value, $read->json('permissions'), 'The read shows what it carries.');

        $this->set($certification, [Permission::AccessAreaView], 'area', $as)->assertStatus(200)->assertJsonPath('permissionsWithin', 'area');
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($holder), $seen), 'What it no longer carries is gone at the next call.');
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonChangeSignInAddress));
        $this->assertSame([[HoldingLimitType::Area, $area->public_id]], $this->limitsOf($holder, Permission::AccessAreaView), 'Within its area, it gives under the area.');

        $this->set($certification, [Permission::CertificationsCertificationHoldingView], 'program', $as)->assertStatus(200)->assertJsonPath('permissionsWithin', 'program');
        $this->assertSame(HoldingLimitType::Program, $this->limitsOf($holder, Permission::CertificationsCertificationHoldingView)[0][0] ?? null, 'Within its program, it gives under the program.');
        $stored = $this->stored(Certification::class)->whereKey($certification->id)->sole();
        $this->assertSame(PermissionsWithin::Program->value, $stored->permissions_within);
        $this->assertSame([Permission::CertificationsCertificationHoldingView->value], $this->carried($certification), 'A set is whole: what it left out is removed.');
    }

    public function test_an_idempotent_repeat_answers_the_first_result_and_sets_and_announces_once(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);
        $headers = [...$as, 'Idempotency-Key' => 'set-'.bin2hex(random_bytes(6))];
        $before = $this->announced($certification);

        $first = $this->set($certification, [Permission::EventsSessionView], 'everywhere', $headers)->assertStatus(200);
        $second = $this->set($certification, [Permission::EventsSessionView], 'everywhere', $headers)->assertStatus(200);

        $this->assertSame($first->json('updatedAt'), $second->json('updatedAt'));
        $this->assertCount(count($before) + 1, $this->announced($certification), 'It is announced once.');
    }

    public function test_a_set_that_changes_nothing_writes_nothing_audits_nothing_and_tells_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);
        $this->set($certification, [Permission::EventsSessionView, Permission::AccessAccessCardCreate], 'everywhere', $as)->assertStatus(200);
        $announced = count($this->announced($certification));
        $audited = DB::table('audit_entries')->count();
        $updatedAt = $this->stored(Certification::class)->whereKey($certification->id)->sole()->updated_at->toIso8601String();
        $this->travel(1)->minutes();

        $this->set($certification, [Permission::AccessAccessCardCreate, Permission::EventsSessionView], 'everywhere', $as)->assertStatus(200);

        $this->assertCount($announced, $this->announced($certification), 'Nobody is told again.');
        $this->assertSame($audited, DB::table('audit_entries')->count(), 'Nothing is audited.');
        $this->assertSame($updatedAt, $this->stored(Certification::class)->whereKey($certification->id)->sole()->updated_at->toIso8601String(), 'Nothing is written.');
    }

    public function test_the_global_admin_permission_is_refused_on_a_certification(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);

        $this->set($certification, [Permission::SystemGlobalAdmin], 'everywhere', $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'globalAdminOnCertification')
            ->assertJsonPath('error.message', "A certification can't carry the global admin permission, because a certification can expire. Give it with a role.");

        $this->assertSame([], $this->carried($certification));
    }

    public function test_a_reach_the_certification_has_no_program_or_area_for_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $noArea = $this->carrying([]);
        $retiredProgram = $this->carrying([]);
        $this->app->make(Programs::class)->retire($this->programTaughtBy($retiredProgram));

        $this->set($noArea, [Permission::CertificationsCertificationHoldingView], 'program', $as)->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed')
            ->assertJsonPath('error.message', 'Only a program\'s instructor certification can carry permissions within its program.');
        $this->set($noArea, [Permission::AccessAreaView], 'area', $as)->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed')
            ->assertJsonPath('error.message', 'Only a certification that belongs to an area can carry permissions within its area.');
        $this->set($retiredProgram, [Permission::CertificationsCertificationHoldingView], 'program', $as)->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed');

        $this->assertSame([], $this->carried($noArea));
    }

    public function test_a_mine_permission_an_unknown_permission_and_an_undeclared_field_are_malformed(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);

        $this->set($certification, [Permission::MembersPersonMineView], 'everywhere', $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonStructure(['error' => ['fields' => ['permissions.0']]]);
        $this->callOperationFromRead('PUT', $this->pathOf($certification).'/permissions', ['permissions' => ['members.person.everything'], 'within' => 'everywhere'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['permissions.0']]]);
        $this->callOperationFromRead('PUT', $this->pathOf($certification).'/permissions', ['permissions' => [], 'within' => 'everywhere', 'carries' => true], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_nobody_raises_a_certification_they_hold_and_lowering_is_taken(): void
    {
        [$admin, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $area = $this->area();
        $carried = [Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::AccessAreaView];
        $certification = $this->carrying($carried, PermissionsWithin::Area, $area);
        $this->grantTo($admin, $certification);

        $this->set($certification, [...$carried, Permission::EventsSessionEdit], 'area', $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRoles')
            ->assertJsonPath('error.message', 'Nobody can raise the permissions of a certification they hold. Another system admin can.');
        $this->set($certification, [...$carried, Permission::AccessPresenceView], 'area', $as)->assertJsonPath('error.code', 'ownRoles');
        $this->set($certification, $carried, 'everywhere', $as)->assertJsonPath('error.code', 'ownRoles');
        $this->preview($certification, [...$carried, Permission::EventsSessionEdit], 'area', $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');

        $this->set($certification, [Permission::EventsSessionView], 'area', $as)->assertStatus(200)->assertJsonPath('permissions', [Permission::EventsSessionView->value]);
        [, $other] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $raised = $this->set($certification, [Permission::EventsSessionView, Permission::EventsSessionEdit], 'everywhere', $other)->assertStatus(200);
        $this->assertEqualsCanonicalizing([Permission::EventsSessionView->value, Permission::EventsSessionEdit->value], $raised->json('permissions'), 'Another system admin raises it.');
    }

    public function test_a_caller_who_lost_the_global_admin_permission_while_waiting_on_the_lock_is_refused(): void
    {
        $made = $this->key([Permission::SystemGlobalAdmin]);
        [$admin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);
        $this->app->make(IntegrationKeyService::class)->revoke($made->key);
        $grant = $this->stored(RoleGrant::class)->where('person_id', $admin->id)->sole();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): true|Refusal => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::system())));
        $set = new CertificationPermissionSet([Permission::EventsSessionView], GrantedWithin::Everywhere);

        foreach ([ActedBy::key($made->key), ActedBy::person($admin)] as $by) {
            $refused = $this->actors->actingAs(FakeActorContext::person(), fn (): Certification|Refusal => $this->app->make(CertificationPermissions::class)->set($certification, $set, $by));
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame('permissionMissing', $refused->code->value);
        }
        $this->assertSame([], $this->carried($certification));
    }

    public function test_a_key_that_holds_the_global_admin_permission_sets_them_and_the_audit_and_the_hook_name_the_key(): void
    {
        $made = $this->key([Permission::SystemGlobalAdmin]);
        $headers = ['MH-Integration-Key' => $made->text->text()];
        $certification = $this->carrying([]);

        $this->set($certification, [Permission::EventsRegistrationClearNoShowExcuse, Permission::EventsRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd], 'everywhere', $headers)->assertStatus(200);

        $row = DB::table('certification_permissions')->where('certification_id', $certification->id)->orderBy('id')->first();
        $this->assertNotNull($row);
        $this->assertActorIsTheKey((string) $row->public_id, $made);
        $hooks = $this->announced($certification);
        $last = end($hooks);
        $this->assertIsArray($last);
        $this->assertSame([null, $made->key->public_id], [$last['changedByPersonId'], $last['changedByIntegrationKeyId']]);
    }

    public function test_a_key_without_the_global_admin_permission_is_refused(): void
    {
        $made = $this->key([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $certification = $this->carrying([]);
        $headers = ['MH-Integration-Key' => $made->text->text()];

        $this->set($certification, [Permission::EventsSessionView], 'everywhere', $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->preview($certification, [Permission::EventsSessionView], 'everywhere', $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $manager] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $this->set($certification, [Permission::EventsSessionView], 'everywhere', $manager)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame([], $this->carried($certification));
    }

    public function test_the_preview_counts_the_holders_and_what_they_would_gain_and_lose_for_each_reach_and_writes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $area = $this->area();
        $sessionsView = [Permission::EventsSessionView, Permission::EventsSessionPublisherView];
        $certification = $this->carrying($sessionsView, null, $area);
        $this->programTaughtBy($certification);
        foreach ([1, 2] as $each) {
            [$holder] = $this->signedIn();
            $this->grantTo($holder, $certification);
        }
        [$revoked] = $this->signedIn();
        $this->revoke($this->grantTo($revoked, $certification));
        $byArea = [Permission::AccessAreaView];
        $byProgram = [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingCreate];

        $everywhere = $this->preview($certification, [...$sessionsView, Permission::MembersPersonListView, Permission::MembersSecondFactorReset], 'everywhere', $as)->assertStatus(200);
        $this->assertSame(2, $everywhere->json('holdersNow'), 'A revoked holding is not counted.');
        $this->assertSame($this->inOrder([Permission::MembersPersonListView, Permission::MembersSecondFactorReset]), $everywhere->json('gained'));
        $this->assertSame([], $everywhere->json('lost'));

        $withinArea = $this->preview($certification, $byArea, 'area', $as)->assertStatus(200);
        $this->assertSame([$this->keys($byArea), $this->inOrder($sessionsView)], [$withinArea->json('gained'), $withinArea->json('lost')]);

        $withinProgram = $this->preview($certification, [...$sessionsView, ...$byProgram], 'program', $as)->assertStatus(200);
        $this->assertSame($this->inOrder($byProgram), $withinProgram->json('gained'));
        $this->assertSame($this->inOrder($sessionsView), $withinProgram->json('lost'), 'Within its program, what may not be limited to a program is lost.');

        $this->preview($certification, [Permission::SystemGlobalAdmin], 'everywhere', $as)->assertStatus(422)->assertJsonPath('error.code', 'globalAdminOnCertification');
        $this->assertSame($this->inOrder($sessionsView), $this->carried($certification), 'A preview writes nothing.');
        $this->assertNull($this->stored(Certification::class)->whereKey($certification->id)->sole()->permissions_within);
    }

    public function test_the_set_is_in_the_certifications_audit_entry_and_its_rows_are_audited(): void
    {
        [$admin, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([], null, $this->area());

        $this->set($certification, [Permission::AccessAccessCardCreate], 'area', $as)->assertStatus(200);

        $changes = $this->changesOf($certification->public_id);
        $this->assertSame('area', $changes['permissionsWithin']['after'] ?? 'missing');
        $row = DB::table('certification_permissions')->where('certification_id', $certification->id)->sole();
        $this->assertSame(Permission::AccessAccessCardCreate->value, $this->changesOf((string) $row->public_id)['permission']['after'] ?? 'missing');
        $entry = DB::table('audit_entries')->where('record_public_id', $certification->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'setCertificationPermissions'], [$entry->actor_person_id, $entry->operation_id]);
    }

    public function test_both_operations_ask_a_recent_reauthentication_and_the_preview_asks_none(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);
        $this->reauthentications->given = false;

        $this->set($certification, [Permission::EventsSessionView], 'everywhere', $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperationFromRead('PATCH', $this->pathOf($certification), ['name' => 'Renamed '.bin2hex(random_bytes(3))], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->preview($certification, [Permission::EventsSessionView], 'everywhere', $as)->assertStatus(200);

        $this->reauthentications->given = true;
        $this->set($certification, [Permission::EventsSessionView], 'everywhere', $as)->assertStatus(200);
    }

    public function test_a_stewards_area_limited_manage_does_not_change_how_long_one_that_carries_permissions_lasts_and_still_changes_its_name(): void
    {
        $area = $this->area();
        $carries = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area, self::VALIDITY_DAYS);
        $plain = $this->carrying([], null, $area, self::VALIDITY_DAYS);
        $steward = $this->steward($area);
        $before = count($this->announced($carries));

        foreach ([
            'the validity' => ['validityDays' => self::VALIDITY_DAYS * 2],
            'the renewal window' => ['renewalOpensDays' => self::RENEWAL_OPENS_DAYS + 1],
            'the days it can still be renewed' => ['renewableDaysAfterExpiry' => self::RENEWABLE_DAYS + 1],
            'the renewal methods' => ['renewalMethods' => []],
            'the program that grants it' => ['programId' => $this->programTaughtBy(null)->public_id],
            'the program that refreshes it' => ['refresherProgramId' => $this->programTaughtBy(null)->public_id],
            'the area' => ['areaId' => $this->area('Area inside', $area)->public_id],
        ] as $what => $change) {
            $this->callOperationFromRead('PATCH', $this->pathOf($carries), $change, $steward)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')
                ->assertJsonPath('error.permission', Permission::SystemGlobalAdmin->value)
                ->assertJsonPath('error.message', "Only a system admin can change how long {$carries->name} lasts, or how it is earned, because it carries permissions.");
            $this->assertSame(self::VALIDITY_DAYS, $this->stored(Certification::class)->whereKey($carries->id)->sole()->validity_days, "A steward's change of {$what} is refused.");
        }

        $name = 'Renamed '.bin2hex(random_bytes(3));
        $this->callOperationFromRead('PATCH', $this->pathOf($carries), ['name' => $name, 'validityDays' => self::VALIDITY_DAYS, 'renewalMethods' => ['grant'], 'areaId' => $area->public_id], $steward)->assertStatus(200)->assertJsonPath('name', $name);
        $this->callOperationFromRead('PATCH', $this->pathOf($plain), ['validityDays' => self::VALIDITY_DAYS * 2], $steward)->assertStatus(200)->assertJsonPath('validityDays', self::VALIDITY_DAYS * 2);
        $this->assertCount($before, $this->announced($carries), 'Nothing guarded changed, so nothing is announced.');
    }

    public function test_a_system_admin_changes_how_long_it_lasts_announced_and_no_area_is_refused_while_it_reaches_its_area(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $area = $this->area();
        $carries = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area, self::VALIDITY_DAYS);
        $before = count($this->announced($carries));

        $this->callOperationFromRead('PATCH', $this->pathOf($carries), ['validityDays' => self::VALIDITY_DAYS * 2], $as)->assertStatus(200);
        $this->assertCount($before + 1, $this->announced($carries), 'The change is announced.');
        $this->callOperationFromRead('PATCH', $this->pathOf($carries), ['areaId' => null], $as)->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed')
            ->assertJsonPath('error.message', 'Only a certification that belongs to an area can carry permissions within its area.');

        $this->assertSame($area->id, $this->stored(Certification::class)->whereKey($carries->id)->sole()->area_id);
    }

    /**
     * Set what a certification carries through the operation.
     *
     * @param  Certification  $certification  The certification.
     * @param  list<Permission>  $permissions  What it carries, the whole list.
     * @param  string  $within  Where it gives them.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function set(Certification $certification, array $permissions, string $within, array $headers): TestResponse
    {
        return $this->callOperationFromRead('PUT', $this->pathOf($certification).'/permissions', ['permissions' => $this->keys($permissions), 'within' => $within], $headers);
    }

    /**
     * Preview what a set would change, through the operation.
     *
     * @param  Certification  $certification  The certification.
     * @param  list<Permission>  $permissions  What it would carry, the whole list.
     * @param  string  $within  Where it would give them.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function preview(Certification $certification, array $permissions, string $within, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', $this->pathOf($certification).'/permissions/preview', ['permissions' => $this->keys($permissions), 'within' => $within], $headers);
    }

    /**
     * The keys a certification carries as stored, in the catalogue's order.
     *
     * @param  Certification  $certification  The certification.
     * @return list<string>
     */
    private function carried(Certification $certification): array
    {
        $stored = DB::table('certification_permissions')->where('certification_id', $certification->id)->pluck('permission')->all();

        return array_values(array_filter(array_map(static fn (Permission $permission): string => $permission->value, Permission::cases()), static fn (string $key): bool => in_array($key, $stored, true)));
    }

    /**
     * A certification's path.
     *
     * @param  Certification  $certification  The certification.
     */
    private function pathOf(Certification $certification): string
    {
        return '/api/v1/certifications/'.$certification->public_id;
    }

    /**
     * The keys of some permissions.
     *
     * @param  list<Permission>  $permissions  The permissions.
     * @return list<string>
     */
    private function keys(array $permissions): array
    {
        return array_map(static fn (Permission $permission): string => $permission->value, $permissions);
    }

    /**
     * The keys of some permissions, in the catalogue's order.
     *
     * @param  list<Permission>  $permissions  The permissions.
     * @return list<string>
     */
    private function inOrder(array $permissions): array
    {
        return $this->keys(array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission, $permissions, true))));
    }

    /**
     * The limits a person holds a permission under, through their holdings, as type and record id.
     *
     * @param  Person  $person  The person.
     * @param  Permission  $permission  The permission.
     * @return list<array{0: HoldingLimitType, 1: string}>
     */
    private function limitsOf(Person $person, Permission $permission): array
    {
        return array_map(
            static fn (LimitedGrant $permissionGrant): array => [$permissionGrant->limit->type, $permissionGrant->limit->recordId],
            $this->app->make(RoleGrantReader::class)->of($person->id)->limited[$permission->value] ?? [],
        );
    }

    /**
     * The facts of each `certification.permissionsChanged` announced about a certification, in order.
     *
     * @param  Certification  $certification  The certification.
     * @return list<array<string, string|int|bool|null>>
     */
    private function announced(Certification $certification): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$name, $details]) {
            if ($name === HookName::CertificationPermissionsChanged && ($details['certificationId'] ?? null) === $certification->public_id) {
                $about[] = $details;
            }
        }

        return $about;
    }

    /**
     * The changes of a record's newest audit entry, by field.
     *
     * @param  string  $recordId  The record's public id.
     * @return array<string, array<string, mixed>>
     */
    private function changesOf(string $recordId): array
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        /** @var list<array<string, mixed>> $changes */
        $changes = json_decode((string) $entry->changes, true, 8, JSON_THROW_ON_ERROR);
        $byField = [];
        foreach ($changes as $change) {
            $byField[(string) $change['field']] = $change;
        }

        return $byField;
    }

    /**
     * An area made now, at the top or inside another.
     *
     * @param  string  $stem  Its name's start.
     * @param  ?Area  $inside  The area it is inside; null for the top.
     */
    private function area(string $stem = 'Area one', ?Area $inside = null): Area
    {
        $details = $inside === null ? null : new AreaDetails($inside->id, $inside->public_id, $inside->name, false, null);
        $made = $this->app->make(AreaFixture::class)->area($stem, $details);

        return $this->app->make(Areas::class)->record($made->id) ?? throw new \LogicException('The area is on record.');
    }

    /**
     * A signed-in steward of an area: every permission of certifications, limited to the area, and the people at view.
     *
     * @param  Area  $area  The area.
     * @return array<string, string> Their headers.
     */
    private function steward(Area $area): array
    {
        [$steward, $headers] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.bin2hex(random_bytes(4)), self::everyPermissionOf([PermissionArea::Certifications])));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($steward, $role, null, ActedBy::system(), new GrantLimit(HoldingLimitType::Area, $area->public_id)));

        return $headers;
    }
}
