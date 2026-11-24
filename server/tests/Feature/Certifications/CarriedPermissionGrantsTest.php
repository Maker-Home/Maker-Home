<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\People\Suspensions;
use App\Contracts\Permissions\HeldCertificationSources;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\PermissionsWithin;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\PermissionGiving;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Permissions\CertificationSourcesTestCase;
use Tests\Support\Certifications\CarriedPermissions;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A certification that carries permissions is granted only by a person who holds them by a role, and
 * never to themselves (docs/design.md PRM-7, CERT-4, CERT-9): by hand, a holder through a certification is
 * refused, the same one or another, and so is a role held within a smaller limit than the certification's:
 * an area inside its area, a sibling area, another course. A role held everywhere, at its area or an area
 * above, or at its course, and a system admin pass. A key passes where it holds every one of them itself,
 * whatever its maker now holds or wherever they are, and never grants its maker; a personal token is its person. A certification that
 * carries nothing is granted as before. Renewing a holding that still stands is not guarded, a grant
 * after a lapse or a revocation is, and revoking never is. The system grants as before. The clock is
 * stopped.
 */
final class CarriedPermissionGrantsTest extends CertificationSourcesTestCase
{
    use CarriedPermissions;

    /** What granting by hand asks, beside what the certification carries: seeing the person, and granting. */
    private const array GRANTING = [Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_holder_through_a_certification_grants_it_to_nobody_and_a_role_holder_and_a_system_admin_do(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView]);
        $alike = $this->carrying([Permission::AccessAreaView]);
        [$holder, $asHolder] = $this->signedIn(self::GRANTING);
        $this->grantTo($holder, $steward);
        [$other, $asOther] = $this->signedIn(self::GRANTING);
        $this->grantTo($other, $alike);
        [, $asRole] = $this->signedIn([...self::GRANTING, Permission::AccessAreaView]);
        [, $asAdmin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $friend = $this->people->person();

        $this->grant($asHolder, $friend, $steward)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld')
            ->assertJsonPath('error.message', "You can't grant {$steward->name}: it carries permissions you don't hold by a role. A person who holds them by a role, or a system admin, can grant it.");
        $this->grant($asOther, $friend, $steward)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant($asHolder, $other, $steward)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->assertSame(0, $this->holdingsOf($friend, $steward), 'Nothing is granted.');

        $this->grant($asRole, $friend, $steward)->assertStatus(200);
        $this->grant($asAdmin, $this->people->person(), $steward)->assertStatus(200);
        $this->assertSame(1, $this->holdingsOf($friend, $steward));
    }

    public function test_within_an_area_a_role_at_that_area_or_one_above_covers_it_and_one_inside_or_beside_does_not(): void
    {
        $fixture = $this->app->make(AreaFixture::class);
        $top = $fixture->area();
        $middle = $fixture->area('Middle', $top);
        $inside = $fixture->area('Inside', $middle);
        $beside = $fixture->area('Beside', $top);
        $steward = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $this->area($middle->id));
        $as = [];
        foreach (['top' => $top->id, 'middle' => $middle->id, 'inside' => $inside->id, 'beside' => $beside->id] as $where => $areaId) {
            [$granter, $as[$where]] = $this->signedIn(self::GRANTING);
            $this->giveWithin($granter, [Permission::AccessAreaView], new HoldingLimit(HoldingLimitType::Area, $areaId));
        }

        $this->grant($as['inside'], $this->people->person(), $steward)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant($as['beside'], $this->people->person(), $steward)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant($as['middle'], $this->people->person(), $steward)->assertStatus(200);
        $this->grant($as['top'], $this->people->person(), $steward)->assertStatus(200);
    }

    public function test_within_a_course_a_role_at_that_course_covers_it_and_one_at_another_course_does_not(): void
    {
        $instructors = $this->carrying([Permission::CertificationsCertificationHoldingRevoke], PermissionsWithin::Course);
        $course = $this->courseTaughtBy($instructors);
        $another = $this->courseTaughtBy(null);
        [$elsewhere, $asElsewhere] = $this->signedIn(self::GRANTING);
        $this->giveWithin($elsewhere, [Permission::CertificationsCertificationHoldingRevoke], new HoldingLimit(HoldingLimitType::Course, $another->public_id));
        [$there, $asThere] = $this->signedIn(self::GRANTING);
        $this->giveWithin($there, [Permission::CertificationsCertificationHoldingRevoke], new HoldingLimit(HoldingLimitType::Course, $course->public_id));
        [, $asNoRole] = $this->signedIn(self::GRANTING);

        $this->grant($asNoRole, $this->people->person(), $instructors)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant($asElsewhere, $this->people->person(), $instructors)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant($asThere, $this->people->person(), $instructors)->assertStatus(200);
    }

    public function test_nobody_grants_it_to_themselves_a_system_admin_included(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView]);
        [$admin, $asAdmin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        [$role, $asRole] = $this->signedIn([...self::GRANTING, Permission::AccessAreaView]);

        $this->grant($asAdmin, $admin, $steward)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')
            ->assertJsonPath('error.message', "You can't grant yourself {$steward->name}: it carries permissions. Another person who may grant it can.");
        $this->grant($asRole, $role, $steward)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->holdingsOf($admin, $steward) + $this->holdingsOf($role, $steward));
        $this->grant($asAdmin, $role, $steward)->assertStatus(200);
    }

    public function test_a_key_grants_it_where_it_holds_what_it_carries_whatever_its_maker_holds_and_never_to_its_maker(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView]);
        $carried = array_map(static fn (PermissionGiving $giving): Permission => $giving->permission, $this->app->make(HeldCertificationSources::class)->givings($steward));
        $byRole = KeysAlone::make($this->app, $this->people, [...self::GRANTING, ...$carried]);
        $fewer = KeysAlone::make($this->app, $this->people, self::GRANTING);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...self::GRANTING]);
        $this->grantTo($maker, $this->carrying([Permission::AccessAreaView]));
        $byCertification = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), [...self::GRANTING, ...$carried], null, null, $maker->publicId()));
        $given = $this->people->person();

        $this->grant(KeysAlone::headers($fewer), $this->people->person(), $steward)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant(KeysAlone::headers($byRole), $this->makerOf($byRole), $steward)->assertJsonPath('error.code', 'ownRecord');
        $this->grant(KeysAlone::headers($byRole), $given, $steward)->assertStatus(200);
        $this->assertSame(1, $this->holdingsOf($given, $steward));
        $this->grant(KeysAlone::headers($byCertification), $this->people->person(), $steward)->assertStatus(200);
    }

    public function test_a_key_whose_maker_lost_the_role_or_is_suspended_or_gone_still_grants_it_and_one_short_of_it_never_does(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView]);
        $carried = array_map(static fn (PermissionGiving $giving): Permission => $giving->permission, $this->app->make(HeldCertificationSources::class)->givings($steward));
        $leaving = KeysAlone::make($this->app, $this->people, [...self::GRANTING, ...$carried]);
        $suspended = KeysAlone::make($this->app, $this->people, [...self::GRANTING, ...$carried]);
        $gone = KeysAlone::make($this->app, $this->people, [...self::GRANTING, ...$carried]);
        $short = KeysAlone::make($this->app, $this->people, self::GRANTING);
        [$admin] = $this->signedIn([Permission::SystemGlobalAdmin]);

        foreach ((new RoleGrant)->newQuery()->where('person_id', $this->makerOf($leaving)->id)->orderBy('id')->get() as $grant) {
            $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));
        }
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($this->makerOf($suspended), 'A test of suspension', ActedBy::person($admin)));
        foreach ((new RoleGrant)->newQuery()->where('person_id', $this->makerOf($short)->id)->orderBy('id')->get() as $grant) {
            $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));
        }

        $this->grant(KeysAlone::headers($leaving), $this->people->person(), $steward)->assertStatus(200);
        $this->grant(KeysAlone::headers($suspended), $this->people->person(), $steward)->assertStatus(200);
        $this->grant(KeysAlone::headers($short), $this->people->person(), $steward)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->assertTrue($this->app->make(Suspensions::class)->reinstate($this->makerOf($suspended), ActedBy::person($admin)));

        $person = $this->people->person();
        DB::beginTransaction();
        try {
            $nobody = $this->app->make(PublicIdGenerator::class)->next()->value;
            $this->app->make(MigrationWindow::class)->during(static function () use ($gone, $nobody): void {
                DB::table('integration_keys')->where('id', $gone->key->id)->update(['made_by_person' => $nobody]);
            });

            $this->grant(KeysAlone::headers($gone), $person, $steward)->assertStatus(200);
            $this->assertSame(1, $this->holdingsOf($person, $steward));
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_personal_token_reads_its_person(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView]);
        [$byRole] = $this->signedIn([...self::GRANTING, Permission::AccessAreaView]);
        [$byCertification] = $this->signedIn(self::GRANTING);
        $this->grantTo($byCertification, $this->carrying([Permission::AccessAreaView]));

        $this->grant($this->callers->withPersonalToken($byCertification)['headers'], $this->people->person(), $steward)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->grant($this->callers->withPersonalToken($byRole)['headers'], $byRole, $steward)->assertJsonPath('error.code', 'ownRecord');
        $this->grant($this->callers->withPersonalToken($byRole)['headers'], $this->people->person(), $steward)->assertStatus(200);
    }

    public function test_one_that_carries_permissions_and_gives_nothing_now_is_guarded_as_carrying_them_and_refused(): void
    {
        $fixture = $this->app->make(AreaFixture::class);
        $areaFacts = $fixture->area();
        $byArea = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $this->area($areaFacts->id));
        $byCourse = $this->carrying([Permission::CertificationsCertificationHoldingRevoke], PermissionsWithin::Course);
        $course = $this->courseTaughtBy($byCourse);
        $unlimitable = $this->carrying([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], PermissionsWithin::Area, $this->area($fixture->area('Shop')->id));
        $fixture->retireStillNamed($areaFacts);
        $this->app->make(Courses::class)->retire($course);
        [$admin, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);

        foreach (['the area retired' => $byArea, 'the course retired' => $byCourse, 'nothing it carries can be limited to its area' => $unlimitable] as $what => $certification) {
            $this->assertSame([], $this->app->make(HeldCertificationSources::class)->givings($certification), "It gives nothing now: {$what}.");
            $this->grant($as, $this->people->person(), $certification)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld')
                ->assertJsonPath('error.message', "You can't grant {$certification->name} now: the permissions it carries don't reach anything at the moment. A system admin changes what it carries first.");
            $this->grant($as, $admin, $certification)->assertJsonPath('error.code', 'ownRecord');
            $this->assertSame(0, $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->count(), $what);
        }
    }

    public function test_nobody_renews_their_own_holding_and_holders_renew_each_other(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], validityDays: self::VALIDITY_DAYS);
        [$one, $asOne] = $this->signedIn();
        [$other] = $this->signedIn();
        $this->grantTo($one, $steward);
        $this->grantTo($other, $steward);
        $made = KeysAlone::make($this->app, $this->people, [...self::GRANTING, Permission::AccessAreaView]);
        $this->grantTo($this->makerOf($made), $steward);
        $this->travel(self::VALIDITY_DAYS - self::RENEWAL_OPENS_DAYS + 2)->days();

        $this->grant($asOne, $one, $steward)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->grant(KeysAlone::headers($made), $this->makerOf($made), $steward)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame([1, 1], [$this->grantsOf($one, $steward), $this->grantsOf($this->makerOf($made), $steward)], 'Neither is renewed.');

        $this->grant($asOne, $other, $steward)->assertStatus(200);
        $this->assertSame(2, $this->grantsOf($other, $steward), 'A holder renews another.');
    }

    public function test_only_a_system_admin_merges_away_a_holding_of_one_that_carries_permissions_even_one_expired(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView], validityDays: self::VALIDITY_DAYS);
        $merged = $this->people->person();
        $kept = $this->people->person();
        $holding = $this->grantTo($merged, $steward);
        $this->travel(self::VALIDITY_DAYS + 3)->days();
        [, $asMerger] = $this->signedIn([Permission::MembersPersonMerge, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $asAdmin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $merge = fn (array $as): TestResponse => $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $as));

        $merge($asMerger)->assertStatus(403)->assertJsonPath('error.code', 'roleHolder')
            ->assertJsonPath('error.message', "The record merged away holds {$steward->name}, which carries permissions, so a system admin merges them.");
        $this->assertSame($merged->id, $this->stored(CertificationHolding::class)->whereKey($holding->id)->sole()->person_id, 'Nothing moves.');

        $merge($asAdmin)->assertStatus(200);
        $this->assertSame($kept->id, $this->stored(CertificationHolding::class)->whereKey($holding->id)->sole()->person_id);
    }

    public function test_a_certification_that_carries_nothing_is_granted_as_before(): void
    {
        $plain = $this->carrying([]);
        [$granter, $as] = $this->signedIn(self::GRANTING);
        $person = $this->people->person();

        $this->grant($as, $person, $plain)->assertStatus(200);
        $this->grant($as, $granter, $plain)->assertStatus(200);

        $this->assertSame([1, 1], [$this->holdingsOf($person, $plain), $this->holdingsOf($granter, $plain)], 'Nor is granting it to oneself guarded.');
    }

    public function test_a_renewal_is_not_guarded_a_grant_after_a_lapse_or_a_revocation_is_and_revoking_never_is(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView], validityDays: self::VALIDITY_DAYS);
        [$due, $expired, $lapsed, $revoked] = [$this->people->person(), $this->people->person(), $this->people->person(), $this->people->person()];
        foreach ([$due, $expired, $lapsed, $revoked] as $holder) {
            $this->grantTo($holder, $steward);
        }
        [, $as] = $this->signedIn([...self::GRANTING, Permission::CertificationsCertificationHoldingRevoke]);

        $revocation = $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$this->holdingOf($revoked, $steward)->public_id.'/revoke', ['reason' => 'Left the crew.'], $as);
        $revocation->assertStatus(200)->assertJsonPath('state', 'revoked');
        $this->grant($as, $revoked, $steward)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->travel(self::VALIDITY_DAYS - self::RENEWAL_OPENS_DAYS + 2)->days();
        $this->grant($as, $due, $steward)->assertStatus(200);
        $this->travel(self::RENEWAL_OPENS_DAYS + 3)->days();
        $this->grant($as, $expired, $steward)->assertStatus(200);
        $this->travel(self::RENEWABLE_DAYS + 3)->days();
        $this->grant($as, $lapsed, $steward)->assertJsonPath('error.code', 'permissionNotHeld');

        $this->assertSame([2, 2], [$this->grantsOf($due, $steward), $this->grantsOf($expired, $steward)], 'Each renewal is a second grant.');
        $this->assertSame(1, $this->grantsOf($lapsed, $steward), 'The lapsed one is not granted again.');
    }

    public function test_the_system_grants_it_as_before_by_hand_and_to_a_course_s_instructors(): void
    {
        $steward = $this->carrying([Permission::AccessAreaView]);
        $instructors = $this->carrying([Permission::CertificationsCertificationHoldingRevoke], PermissionsWithin::Course);
        $course = $this->courseTaughtBy($instructors);
        $person = $this->people->person();

        $this->grantTo($person, $steward);
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));

        $this->assertSame(1, $this->holdingsOf($person, $instructors));
        $this->assertInstanceOf(Refusal::class, DB::transaction(fn (): CertificationHolding|Refusal => $this->app->make(CertificationHoldings::class)->grant($this->people->person(), $this->locked($steward), GrantMethod::Hand, ActedBy::person($person), null)), 'A person on record is held to it.');
    }

    /**
     * Grant a certification by hand through the operation.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What.
     * @return TestResponse<Response>
     */
    private function grant(array $as, Person $person, Certification $certification): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id, 'note' => 'Checked one to one.'], $as);
    }

    /**
     * How many holdings a person has of a certification, revoked ones included.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function holdingsOf(Person $person, Certification $certification): int
    {
        return $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->count();
    }

    /**
     * A person's one holding of a certification.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function holdingOf(Person $person, Certification $certification): CertificationHolding
    {
        return $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->sole();
    }

    /**
     * How many grants a person's holdings of a certification have.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function grantsOf(Person $person, Certification $certification): int
    {
        return DB::table('certification_grants')->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->select('id'))->count();
    }

    /**
     * A certification, taken for update in the transaction around the call.
     *
     * @param  Certification  $certification  The certification.
     */
    private function locked(Certification $certification): Certification
    {
        return (new Certification)->newQuery()->whereKey($certification->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * An area by its public id.
     *
     * @param  string  $id  The area's public id.
     */
    private function area(string $id): Area
    {
        return $this->stored(Area::class)->where('public_id', $id)->sole();
    }
}
