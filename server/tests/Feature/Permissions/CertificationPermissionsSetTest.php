<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Permissions\HeldCertificationSources;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Permissions\GivenWithin;
use App\Http\Requests\Certifications\ChangeCertificationRequest;
use App\Http\Requests\Certifications\PreviewCertificationPermissionsRequest;
use App\Http\Requests\Certifications\SetCertificationPermissionsRequest;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Areas\Areas;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Certifications\PermissionsColumns;
use App\Services\Courses\Courses;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationChange;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\EventGround\AreaFacts;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\LimitedGiving;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * Setting what a certification carries (docs/design.md PRM-3, PRM-5, PRM-7, CERT-1, SEC-59, AUD-1): only a
 * holder of the global admin permission, a person or an integration key, sets it, whole, behind a recent
 * reauthentication, and the holders hold it at their next call. A certification never carries the global
 * admin permission, reaches its course only as a course's instructor certification and its area only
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

    public function test_a_system_admin_sets_levels_permissions_apart_and_each_reach_and_the_holders_follow_at_their_next_call(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $area = $this->area();
        $certification = $this->carrying([], null, $area);
        $this->courseTaughtBy($certification);
        [$holder] = $this->signedIn();
        $this->grantTo($holder, $certification);
        // One no relationship gives, so only what the certification carries gives it.
        $seen = array_values(array_filter(LevelPermissions::includedBy(PermissionArea::Members, Level::View), static fn (Permission $permission): bool => $permission->relationships() === []))[0];

        $answer = $this->set($certification, ['members' => 'view'], [Permission::MembersPersonChangeSignInAddress], 'everywhere', $as)->assertStatus(200);
        $this->assertSame(['view', [Permission::MembersPersonChangeSignInAddress->value], 'everywhere'], [$answer->json('levels.members'), $answer->json('permissionsApart'), $answer->json('permissionsWithin')]);
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), $seen), 'The holder holds its level at the next call.');
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonChangeSignInAddress), 'And the permission apart, one of account recovery.');
        $read = $this->callOperation('GET', '/api/v1/certifications/'.$certification->public_id, headers: $as)->assertStatus(200);
        $this->assertSame('view', $read->json('levels.members'), 'The read shows what it carries.');

        $this->set($certification, ['access' => 'view'], [], 'area', $as)->assertStatus(200)->assertJsonPath('permissionsWithin', 'area');
        $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($holder), $seen), 'What it no longer carries is gone at the next call.');
        $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonChangeSignInAddress));
        $this->assertSame([[HoldingLimitType::Area, $area->public_id]], $this->limitsOf($holder, Permission::AccessAreaView), 'Within its area, it gives under the area.');

        $this->set($certification, ['certifications' => 'view'], [], 'course', $as)->assertStatus(200)->assertJsonPath('permissionsWithin', 'course');
        $this->assertSame(HoldingLimitType::Course, $this->limitsOf($holder, Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView)[0][0] ?? null, 'Within its course, it gives under the course.');
        $stored = $this->stored(Certification::class)->whereKey($certification->id)->sole();
        $this->assertSame(['view', 'none', PermissionsWithin::Course->value], [$stored->certifications_level, $stored->access_level, $stored->permissions_within]);
        $this->assertSame(0, $this->stored(CertificationPermissionApart::class)->where('certification_id', $certification->id)->count(), 'A set is whole: the permission apart left out is removed.');
    }

    public function test_an_idempotent_repeat_answers_the_first_result_and_sets_and_announces_once(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);
        $headers = [...$as, 'Idempotency-Key' => 'set-'.bin2hex(random_bytes(6))];
        $before = $this->announced($certification);

        $first = $this->set($certification, ['events' => 'view'], [], 'everywhere', $headers)->assertStatus(200);
        $second = $this->set($certification, ['events' => 'view'], [], 'everywhere', $headers)->assertStatus(200);

        $this->assertSame($first->json('updatedAt'), $second->json('updatedAt'));
        $this->assertCount(count($before) + 1, $this->announced($certification), 'It is announced once.');
    }

    public function test_a_set_that_changes_nothing_writes_nothing_audits_nothing_and_tells_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);
        $this->set($certification, ['events' => 'view'], [Permission::AccessAccessCardCreate], 'everywhere', $as)->assertStatus(200);
        $announced = count($this->announced($certification));
        $audited = DB::table('audit_entries')->count();
        $updatedAt = $this->stored(Certification::class)->whereKey($certification->id)->sole()->updated_at->toIso8601String();
        $this->travel(1)->minutes();

        $this->set($certification, ['events' => 'view'], [Permission::AccessAccessCardCreate], 'everywhere', $as)->assertStatus(200);

        $this->assertCount($announced, $this->announced($certification), 'Nobody is told again.');
        $this->assertSame($audited, DB::table('audit_entries')->count(), 'Nothing is audited.');
        $this->assertSame($updatedAt, $this->stored(Certification::class)->whereKey($certification->id)->sole()->updated_at->toIso8601String(), 'Nothing is written.');
    }

    public function test_the_global_admin_permission_is_refused_on_a_certification(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);

        $this->set($certification, [], [Permission::SystemGlobalAdmin], 'everywhere', $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'globalAdminOnCertification')
            ->assertJsonPath('error.message', "A certification can't carry the global admin permission, because a certification can run out. Give it with a role.");

        $this->assertSame(0, $this->stored(CertificationPermissionApart::class)->where('certification_id', $certification->id)->count());
    }

    public function test_a_reach_the_certification_has_no_course_or_area_for_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $noArea = $this->carrying([]);
        $retiredCourse = $this->carrying([]);
        $this->app->make(Courses::class)->retire($this->courseTaughtBy($retiredCourse));

        $this->set($noArea, ['certifications' => 'view'], [], 'course', $as)->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed')
            ->assertJsonPath('error.message', 'Only a course\'s instructor certification can carry permissions within its course.');
        $this->set($noArea, ['access' => 'view'], [], 'area', $as)->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed')
            ->assertJsonPath('error.message', 'Only a certification managed from an area can carry permissions within its area.');
        $this->set($retiredCourse, ['certifications' => 'view'], [], 'course', $as)->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed');

        $this->assertSame('none', $this->stored(Certification::class)->whereKey($noArea->id)->sole()->certifications_level);
    }

    public function test_a_permission_at_a_level_among_those_apart_and_an_unknown_level_are_malformed(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);

        $this->set($certification, [], [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], 'everywhere', $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonStructure(['error' => ['fields' => ['permissionsApart.0']]]);
        $this->set($certification, ['members' => 'everything'], [], 'everywhere', $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['levels.members']]]);
        $this->callOperationFromRead('PUT', $this->pathOf($certification).'/permissions', ['levels' => $this->levels([]), 'permissionsApart' => [], 'within' => 'everywhere', 'carries' => true], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_nobody_raises_a_certification_they_hold_and_lowering_is_taken(): void
    {
        [$admin, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $area = $this->area();
        $certification = $this->carrying([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::AccessAreaView], PermissionsWithin::Area, $area);
        $this->grantTo($admin, $certification);

        $this->set($certification, ['events' => 'manage', 'access' => 'view'], [], 'area', $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRoles')
            ->assertJsonPath('error.message', 'Nobody can raise the permissions of a certification they hold. Another system admin can.');
        $this->set($certification, ['events' => 'view', 'access' => 'view'], [Permission::AccessPresenceView], 'area', $as)->assertJsonPath('error.code', 'ownRoles');
        $this->set($certification, ['events' => 'view', 'access' => 'view'], [], 'everywhere', $as)->assertJsonPath('error.code', 'ownRoles');
        $this->preview($certification, ['events' => 'manage'], [], 'area', $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRoles');

        $this->set($certification, ['events' => 'view'], [], 'area', $as)->assertStatus(200)->assertJsonPath('levels.access', 'none');
        [, $other] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $this->set($certification, ['events' => 'manage'], [], 'everywhere', $other)->assertStatus(200)->assertJsonPath('levels.events', 'manage');
    }

    public function test_a_caller_who_lost_the_global_admin_permission_while_waiting_on_the_lock_is_refused(): void
    {
        $made = $this->key([Permission::SystemGlobalAdmin]);
        [$admin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);
        $this->app->make(IntegrationKeyService::class)->revoke($made->key);
        $grant = $this->stored(RoleGrant::class)->where('person_id', $admin->id)->sole();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): true|Refusal => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::system())));
        $set = new CertificationPermissionSet(new AreaLevels([...$this->levelsOf([]), 'events' => Level::View]), [], GivenWithin::Everywhere);

        foreach ([ActedBy::key($made->key), ActedBy::person($admin)] as $by) {
            $refused = $this->actors->actingAs(FakeActorContext::person(), fn (): Certification|Refusal => $this->app->make(CertificationPermissions::class)->set($certification, $set, $by));
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame('permissionMissing', $refused->code->value);
        }
        $this->assertSame('none', $this->stored(Certification::class)->whereKey($certification->id)->sole()->events_level);
    }

    public function test_a_key_that_holds_the_global_admin_permission_sets_them_and_the_audit_and_the_hook_name_the_key(): void
    {
        $made = $this->key([Permission::SystemGlobalAdmin]);
        $headers = ['MH-Integration-Key' => $made->text->text()];
        $certification = $this->carrying([]);

        $this->set($certification, ['events' => 'view'], [Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd], 'everywhere', $headers)->assertStatus(200);

        $this->assertActorIsTheKey($certification->public_id, $made);
        $row = $this->stored(CertificationPermissionApart::class)->where('certification_id', $certification->id)->sole();
        $this->assertActorIsTheKey($row->public_id, $made);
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

        $this->set($certification, ['events' => 'view'], [], 'everywhere', $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->preview($certification, ['events' => 'view'], [], 'everywhere', $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $manager] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $this->set($certification, ['events' => 'view'], [], 'everywhere', $manager)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame('none', $this->stored(Certification::class)->whereKey($certification->id)->sole()->events_level);
    }

    public function test_the_preview_counts_the_holders_and_what_they_would_gain_and_lose_for_each_reach_and_writes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $area = $this->area();
        $certification = $this->carrying([Permission::EventsEventView, Permission::EventsEventPublisherView], null, $area);
        $this->courseTaughtBy($certification);
        foreach ([1, 2] as $each) {
            [$holder] = $this->signedIn();
            $this->grantTo($holder, $certification);
        }
        [$revoked] = $this->signedIn();
        $this->revoke($this->grantTo($revoked, $certification));
        $eventsView = LevelPermissions::includedBy(PermissionArea::Events, Level::View);
        $byArea = $this->limitable(LevelPermissions::includedBy(PermissionArea::Access, Level::View), HoldingLimitType::Area);
        $byCourse = $this->limitable(LevelPermissions::includedBy(PermissionArea::Certifications, Level::Edit), HoldingLimitType::Course);

        $everywhere = $this->preview($certification, ['events' => 'view', 'members' => 'view'], [Permission::MembersSecondFactorReset], 'everywhere', $as)->assertStatus(200);
        $this->assertSame(2, $everywhere->json('holdersNow'), 'A revoked holding is not counted.');
        $this->assertSame($this->inOrder([...LevelPermissions::includedBy(PermissionArea::Members, Level::View), Permission::MembersSecondFactorReset]), $everywhere->json('gained'));
        $this->assertSame([], $everywhere->json('lost'));

        $withinArea = $this->preview($certification, ['access' => 'view'], [], 'area', $as)->assertStatus(200);
        $this->assertSame([$this->keys($byArea), $this->keys($eventsView)], [$withinArea->json('gained'), $withinArea->json('lost')]);

        $withinCourse = $this->preview($certification, ['events' => 'view', 'certifications' => 'edit'], [], 'course', $as)->assertStatus(200);
        $this->assertSame($this->keys($byCourse), $withinCourse->json('gained'));
        $this->assertSame($this->keys(array_values(array_filter($eventsView, static fn (Permission $permission): bool => ! in_array($permission, $byCourse, true)))), $withinCourse->json('lost'), 'Within its course, what may not be limited to a course is lost.');

        $this->preview($certification, [], [Permission::SystemGlobalAdmin], 'everywhere', $as)->assertStatus(422)->assertJsonPath('error.code', 'globalAdminOnCertification');
        $stored = $this->stored(Certification::class)->whereKey($certification->id)->sole();
        $this->assertSame(['view', 'none', null], [$stored->events_level, $stored->members_level, $stored->permissions_within], 'A preview writes nothing.');
    }

    public function test_the_set_is_in_the_certifications_audit_entry_and_its_apart_rows_are_audited(): void
    {
        [$admin, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([], null, $this->area());

        $this->set($certification, ['access' => 'edit'], [Permission::AccessAccessCardCreate], 'area', $as)->assertStatus(200);

        $changes = $this->changesOf($certification->public_id);
        $this->assertSame(['none', 'edit'], [$changes['accessLevel']['before'] ?? 'missing', $changes['accessLevel']['after'] ?? 'missing']);
        $this->assertSame('area', $changes['permissionsWithin']['after'] ?? 'missing');
        $row = $this->stored(CertificationPermissionApart::class)->where('certification_id', $certification->id)->sole();
        $this->assertSame(Permission::AccessAccessCardCreate->value, $this->changesOf($row->public_id)['permission']['after'] ?? 'missing');
        $entry = DB::table('audit_entries')->where('record_public_id', $certification->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'setCertificationPermissions'], [$entry->actor_person_id, $entry->operation_id]);
    }

    public function test_both_operations_ask_a_recent_reauthentication_and_the_preview_asks_none(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $certification = $this->carrying([]);
        $this->reauthentications->given = false;

        $this->set($certification, ['events' => 'view'], [], 'everywhere', $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperationFromRead('PATCH', $this->pathOf($certification), ['name' => 'Renamed '.bin2hex(random_bytes(3))], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->preview($certification, ['events' => 'view'], [], 'everywhere', $as)->assertStatus(200);

        $this->reauthentications->given = true;
        $this->set($certification, ['events' => 'view'], [], 'everywhere', $as)->assertStatus(200);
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
            'the course that grants it' => ['courseId' => $this->courseTaughtBy(null)->public_id],
            'the course that refreshes it' => ['refresherCourseId' => $this->courseTaughtBy(null)->public_id],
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
            ->assertJsonPath('error.message', 'Only a certification managed from an area can carry permissions within its area.');

        $this->assertSame($area->id, $this->stored(Certification::class)->whereKey($carries->id)->sole()->area_id);
    }

    public function test_while_the_migration_is_pending_a_change_of_how_long_it_lasts_is_taken_and_its_answer_carries_nothing(): void
    {
        [$person] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $certification = $this->carrying([], null, null, self::VALIDITY_DAYS);
        $caller = $this->callerNow($person);
        $pending = [CertificationSources::class, HeldCertificationSources::class, PermissionsColumns::class, CertificationPermissions::class, Certifications::class, CertificationAnswers::class, RoleHoldings::class];

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE certification_holding_uses');
                DB::statement('DROP TABLE certification_permissions_apart');
                foreach (PermissionArea::cases() as $area) {
                    DB::statement('ALTER TABLE certifications DROP COLUMN '.$area->value.'_level');
                }
                DB::statement('ALTER TABLE certifications DROP COLUMN permissions_within');
            });
            foreach ($pending as $service) {
                $this->app->forgetInstance($service);
            }
            $changed = $this->actors->actingAs(FakeActorContext::person(), fn (): Certification|Refusal => $this->app->make(Certifications::class)->change(
                $this->stored(Certification::class)->whereKey($certification->id)->sole(),
                new CertificationChange(changesValidity: true, validityDays: self::VALIDITY_DAYS * 2),
                ActedBy::person($person),
            ));
            $this->assertInstanceOf(Certification::class, $changed, 'A change of how long it lasts is taken.');
            $answer = $this->app->make(CertificationAnswers::class)->certification($changed, $caller);
            $this->assertSame([Level::None, [], GivenWithin::Everywhere], [$answer->levels->members, $answer->permissionsApart, $answer->permissionsWithin], 'It answers that it carries nothing.');
        } finally {
            DB::rollBack();
            foreach ($pending as $service) {
                $this->app->forgetInstance($service);
            }
        }
    }

    /**
     * Set what a certification carries through the operation.
     *
     * @param  Certification  $certification  The certification.
     * @param  array<string, string>  $levels  The levels above none, by area.
     * @param  list<Permission>  $apart  The permissions apart.
     * @param  string  $within  Where they reach.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function set(Certification $certification, array $levels, array $apart, string $within, array $headers): TestResponse
    {
        return $this->callOperationFromRead('PUT', $this->pathOf($certification).'/permissions', ['levels' => $this->levels($levels), 'permissionsApart' => $this->keys($apart), 'within' => $within], $headers);
    }

    /**
     * Ask what a set would do, through the operation.
     *
     * @param  Certification  $certification  The certification.
     * @param  array<string, string>  $levels  The levels above none, by area.
     * @param  list<Permission>  $apart  The permissions apart.
     * @param  string  $within  Where they reach.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function preview(Certification $certification, array $levels, array $apart, string $within, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', $this->pathOf($certification).'/permissions/preview', ['levels' => $this->levels($levels), 'permissionsApart' => $this->keys($apart), 'within' => $within], $headers);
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
     * Every area's level as the body sends it: none but where given.
     *
     * @param  array<string, string>  $given  The levels above none, by area.
     * @return array<string, string>
     */
    private function levels(array $given): array
    {
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = $given[$area->value] ?? 'none';
        }

        return $levels;
    }

    /**
     * Every area's level: none but where given.
     *
     * @param  array<string, Level>  $given  The levels above none, by area.
     * @return array<string, Level>
     */
    private function levelsOf(array $given): array
    {
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = $given[$area->value] ?? Level::None;
        }

        return $levels;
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
     * Those of some permissions that may be limited to a type of record.
     *
     * @param  list<Permission>  $permissions  The permissions.
     * @param  HoldingLimitType  $type  The type.
     * @return list<Permission>
     */
    private function limitable(array $permissions, HoldingLimitType $type): array
    {
        $limit = new HoldingLimit($type, 'AAAAAAAAAAAAAAAAAAAAAA');

        return array_values(array_filter($permissions, static fn (Permission $permission): bool => $limit->limits($permission)));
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
            static fn (LimitedGiving $giving): array => [$giving->limit->type, $giving->limit->recordId],
            $this->app->make(RoleHoldings::class)->of($person->id)->limited[$permission->value] ?? [],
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
        foreach ($this->hooks->announced as [$name, $facts]) {
            if ($name === HookName::CertificationPermissionsChanged && ($facts['certificationId'] ?? null) === $certification->public_id) {
                $about[] = $facts;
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
        $facts = $inside === null ? null : new AreaFacts($inside->id, $inside->public_id, $inside->name, false, null);
        $made = $this->app->make(AreaFixture::class)->area($stem, $facts);

        return $this->app->make(Areas::class)->record($made->id) ?? throw new \LogicException('The area is on record.');
    }

    /**
     * A signed-in steward of an area: certifications at manage, limited to the area, and the people at view.
     *
     * @param  Area  $area  The area.
     * @return array<string, string> Their headers.
     */
    private function steward(Area $area): array
    {
        [$steward, $headers] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $levels = $this->levelsOf(['certifications' => Level::Manage]);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.bin2hex(random_bytes(4)), new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($steward, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $area->public_id)));

        return $headers;
    }
}
