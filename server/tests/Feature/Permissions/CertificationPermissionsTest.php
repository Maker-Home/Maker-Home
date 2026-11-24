<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Permissions\HeldCertificationSources;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\People\Person;
use App\Services\Areas\Areas;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Certifications\CertificationStandings;
use App\Services\Certifications\PermissionsColumns;
use App\Services\Courses\Courses;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\HoldingUses;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleHoldings;
use App\Support\Certifications\CertificationFacts;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Permissions\CertificationGiven;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\HoldingRef;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\PermissionGiving;
use App\Support\Permissions\PermissionHolding;
use Database\Fixtures\AreaFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\MemoryLogger;
use Tests\Support\Permissions\GivenToRoles;

/**
 * A permission held through a certification (docs/design.md PRM-1, PRM-3, PRM-5, CERT-2, CERT-6, CERT-9):
 * what a holding gives everywhere and within its area or its course, through the same answer a role's
 * does; that it gives while it counts, current or due for renewal, and stops at the next call once it is
 * expired, lapsed or revoked, or the certification is deleted, and gives again on renewal; that a limit
 * whose record is gone gives nothing; who holds a permission; the stamp of use; and that a certification
 * never counts as the role held.
 */
final class CertificationPermissionsTest extends CertificationSourcesTestCase
{
    public function test_a_certification_gives_what_it_carries_everywhere_and_one_that_carries_nothing_gives_nothing(): void
    {
        [$holder] = $this->signedIn();
        [$other] = $this->signedIn();
        $this->grantTo($holder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $this->grantTo($other, $this->carrying([]));

        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList));
        $this->assertTrue($this->answers()->holdsForEveryRecord($this->callerNow($holder), Permission::MembersPersonList), 'Everywhere is every record.');
        $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($holder), Permission::MoneyPaymentList), 'It gives only what it carries.');
        $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($other), Permission::MembersPersonList), 'A certification that carries nothing gives nothing.');
        $this->assertFalse($this->app->make(RoleHoldings::class)->of($other->id)->holdsAnySource());
        $this->assertTrue($this->app->make(RoleHoldings::class)->of($holder->id)->holdsAnySource());
    }

    public function test_a_certification_within_its_area_reaches_that_area_and_those_inside_it_and_not_a_sibling(): void
    {
        [$areas, $inside, $sibling] = $this->areas();
        [$holder] = $this->signedIn();
        $this->grantTo($holder, $this->carrying([Permission::AccessAreaView, Permission::MembersPersonIdentify, Permission::MembersPersonListView], PermissionsWithin::Area, $areas));
        $answers = $this->answers();
        $caller = $this->callerNow($holder);

        $this->assertTrue($answers->forRecord($caller, Permission::AccessAreaView, $areas), 'Its own area.');
        $this->assertTrue($answers->forRecord($caller, Permission::AccessAreaView, $inside), 'An area inside it.');
        $this->assertRefusedWith('notFound', $answers->forRecord($caller, Permission::AccessAreaView, $sibling), 'A sibling area is not there to it.');
        $this->assertRefusedWith('permissionMissing', $answers->holdsForEveryRecord($caller, Permission::AccessAreaView), 'A limit never gives a permission for every record.');
        $this->assertRefusedWith('permissionMissing', $answers->forOperation($caller, Permission::MembersPersonList), 'A permission that may not be limited to an area gives nothing within one.');
        $this->assertSame([$areas->public_id], $answers->limitedTo($caller, Permission::AccessAreaView, HoldingLimitType::Area));
    }

    public function test_a_certification_within_its_course_reaches_what_its_course_grants_or_refreshes(): void
    {
        $teachers = $this->carrying([Permission::CertificationsCertificationHoldingCreate, Permission::MembersDateOfBirthView], PermissionsWithin::Course);
        $course = $this->courseTaughtBy($teachers);
        $granted = $this->carrying([], course: $course);
        $refreshed = $this->carrying([], refresher: $course);
        $elsewhere = $this->carrying([], course: $this->courseTaughtBy(null));
        [$holder] = $this->signedIn();
        $this->grantTo($holder, $teachers);
        $answers = $this->answers();
        $caller = $this->callerNow($holder);

        $this->assertTrue($answers->forRecord($caller, Permission::CertificationsCertificationHoldingCreate, $granted), 'What its course grants.');
        $this->assertTrue($answers->forRecord($caller, Permission::CertificationsCertificationHoldingCreate, $refreshed), 'What its course refreshes.');
        $this->assertRefusedWith('notFound', $answers->forRecord($caller, Permission::CertificationsCertificationHoldingCreate, $elsewhere), 'What another course grants is not there to it.');
        $this->assertRefusedWith('permissionMissing', $answers->forOperation($caller, Permission::MembersDateOfBirthView), 'A permission that may not be limited to a course gives nothing within one.');
        $this->assertSame([$course->public_id], $answers->limitedTo($caller, Permission::CertificationsCertificationHoldingCreate, HoldingLimitType::Course));
    }

    public function test_a_holding_gives_while_current_or_due_and_stops_at_the_next_call_once_expired_and_gives_again_on_renewal(): void
    {
        $start = now()->toImmutable();
        [$holder] = $this->signedIn();
        $certification = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS);
        $this->grantTo($holder, $certification);

        $this->travelTo($start->addDays(self::VALIDITY_DAYS - 2));
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList), 'Due for renewal counts.');
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList), 'Expired, though still renewable, does not count.');
        $this->grantTo($holder, $certification);
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList), 'A renewal gives it again at the next call.');
    }

    public function test_a_lapsed_a_revoked_and_a_deleted_certification_give_nothing(): void
    {
        $start = now()->toImmutable();
        [$lapses] = $this->signedIn();
        [$revoked] = $this->signedIn();
        [$deleted] = $this->signedIn();
        $this->grantTo($lapses, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS));
        $holding = $this->grantTo($revoked, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $retiring = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->grantTo($deleted, $retiring);
        $this->assertTrue($this->answers()->forOperation($this->callerNow($revoked), Permission::MembersPersonList));

        $this->revoke($holding);
        $this->app->make(Certifications::class)->delete($retiring);
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + self::RENEWABLE_DAYS + 1));

        foreach (['lapsed' => $lapses, 'revoked' => $revoked, 'deleted' => $deleted] as $what => $person) {
            $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($person), Permission::MembersPersonList), "A {$what} certification gives nothing.");
            $this->assertFalse($this->app->make(RoleHoldings::class)->of($person->id)->holdsAnySource(), "A {$what} certification is no source.");
        }
    }

    public function test_a_limit_whose_record_is_gone_gives_nothing_and_is_logged(): void
    {
        $fixture = $this->app->make(AreaFixture::class);
        $areaFacts = $fixture->area();
        $area = $this->areaOf($areaFacts->id);
        $byArea = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area);
        $noArea = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area);
        $byCourse = $this->carrying([Permission::CertificationsCertificationHoldingCreate], PermissionsWithin::Course);
        $course = $this->courseTaughtBy($byCourse);
        [$holder] = $this->signedIn();
        foreach ([$byArea, $noArea, $byCourse] as $certification) {
            $this->grantTo($holder, $certification);
        }
        $this->assertNotSame([], $this->sources()->givings($byArea), 'Its area stands.');
        $this->assertNotSame([], $this->sources()->givings($byCourse), 'Its course stands.');

        $fixture->retireStillNamed($areaFacts);
        $this->app->make(Courses::class)->retire($course);
        $log = new MemoryLogger;
        $sources = $this->sources($log);

        foreach (['the area retired' => $byArea, 'managed from no area' => $noArea, 'the course retired' => $byCourse] as $what => $certification) {
            $this->assertSame([], $sources->givings($certification->refresh()), "With {$what}, it gives nothing.");
        }
        $this->assertCount(3, array_filter($log->entries(), static fn (array $entry): bool => str_contains($entry['message'], 'whose record is gone')), 'Each is logged.');
        $this->assertSame([], $this->app->make(RoleHoldings::class)->of($holder->id)->limited, 'The holder is given nothing under any of them.');
    }

    public function test_a_permission_apart_the_catalogue_no_longer_holds_and_the_global_admin_permission_give_nothing(): void
    {
        [$holder] = $this->signedIn();
        $certification = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        DB::transaction(static function () use ($certification): void {
            // Rows no service writes: a key renamed in the code since, and the one permission a certification never carries.
            (new CertificationPermissionApart(['certification_id' => $certification->id, 'permission' => 'members.renamedSince']))->save();
            (new CertificationPermissionApart(['certification_id' => $certification->id, 'permission' => Permission::SystemGlobalAdmin->value]))->save();
        });
        $this->grantTo($holder, $certification);
        $log = new MemoryLogger;

        $given = array_map(static fn (PermissionGiving $giving): Permission => $giving->permission, $this->sources($log)->givings($certification));
        $this->assertSame(LevelPermissions::givenBy($certification->levels(), []), $given, 'It gives what its levels give, and neither row.');
        $this->assertCount(2, $log->messages('warning'), 'Both are logged.');
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList), 'What else it carries still gives.');
        $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($holder), Permission::MoneyPaymentList), 'It gives nobody every permission.');
        $this->assertNotContains($holder->id, $this->app->make(RoleHoldings::class)->lastingSystemAdmins());
        $this->assertNotContains($holder->id, array_map(static fn (PermissionHolding $holding): int => $holding->person->id, $this->app->make(RoleHoldings::class)->holders(Permission::SystemGlobalAdmin)));
    }

    public function test_holders_list_each_holder_with_the_certifications_that_give_it_everywhere_or_under_their_limits(): void
    {
        $area = $this->areaOf($this->app->make(AreaFixture::class)->area()->id);
        [$whole] = $this->signedIn();
        [$limited] = $this->signedIn();
        [$byRole] = $this->signedIn([Permission::AccessAreaView]);
        $everywhere = $this->carrying([Permission::AccessAreaView]);
        $within = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area);
        $this->grantTo($whole, $everywhere);
        $this->grantTo($limited, $within);

        $holders = [];
        foreach ($this->app->make(RoleHoldings::class)->holders(Permission::AccessAreaView) as $holding) {
            $holders[$holding->person->id] = $holding;
        }

        $this->assertSame([$everywhere->id], array_map(static fn (CertificationGiven $given): int => $given->certification->id, $holders[$whole->id]->certifications));
        $this->assertSame([], $holders[$whole->id]->limitedTo, 'Held everywhere.');
        $this->assertSame([], $holders[$whole->id]->roles);
        $this->assertSame([$within->id], array_map(static fn (CertificationGiven $given): int => $given->certification->id, $holders[$limited->id]->certifications));
        $this->assertEquals([new HoldingLimit(HoldingLimitType::Area, $area->public_id)], $holders[$limited->id]->limitedTo);
        $this->assertCount(1, $holders[$byRole->id]->roles, 'A role\'s holder is listed beside them.');
        $this->assertSame([], $holders[$byRole->id]->certifications);
        $keys = array_keys($holders);
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys, 'In the order the people were first recorded.');
    }

    public function test_a_use_stamps_the_certification_holding_at_most_once_an_hour(): void
    {
        $start = now()->toImmutable();
        [$holder] = $this->signedIn();
        $holding = $this->grantTo($holder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $stamp = static fn (): ?string => DB::table('certification_holding_uses')->where('certification_holding_id', $holding->id)->value('last_used_at');

        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList));
        $first = $stamp();
        $this->assertNotNull($first, 'The holding that gave it is stamped.');
        $this->travelTo($start->addMinutes(30));
        $this->app->forgetInstance(HoldingUses::class);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList));
        $this->assertSame($first, $stamp(), 'Within the hour the stamp stands.');
        $this->travelTo($start->addMinutes(61));
        $this->app->forgetInstance(HoldingUses::class);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->assertTrue($this->answers()->forOperation($this->callerNow($holder), Permission::MembersPersonList));
        $this->assertNotSame($first, $stamp(), 'After the hour it is stamped again.');
    }

    public function test_a_certification_never_counts_as_the_role_held(): void
    {
        $permissions = [Permission::MembersPersonIdentify, Permission::MembersPersonListView];
        [$byRole] = $this->signedIn($permissions);
        [$certified] = $this->signedIn();
        $this->grantTo($certified, $this->carrying($permissions));
        $role = $this->app->make(RoleHoldings::class)->of($byRole->id)->roles[0];
        $held = $this->app->make(RoleHoldings::class)->of($certified->id);

        $this->assertSame([], $held->roles);
        $this->assertSame([], $held->rolesHeldWhole());
        $this->assertSame([], $held->whole);
        $this->assertSame([], $held->holdingsOf([$role]));
        $this->assertNotContains($certified->id, array_map(static fn (Person $person): int => $person->id, $this->app->make(PeopleSets::class)->people(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id))), 'Not in the set of a role\'s holders.');
        $this->assertRefusedWith('permissionMissing', $this->answers()->forOperation($this->callerNow($certified), Permission::SystemQueueWork), 'Not a worker of a queue given to a role.');
        $this->assertTrue($this->answers()->forOperation($this->callerNow($byRole), Permission::SystemQueueWork), 'A role held is.');
        $this->assertRefusedWith('notFound', $this->answers()->forRecord($this->callerNow($certified), Permission::SystemQueueWork, new GivenToRoles([$role->id])), 'A record given to a role is not reached.');
        $this->assertNotContains($certified->id, $this->app->make(RoleHoldings::class)->lastingSystemAdmins());
    }

    public function test_reading_what_a_person_holds_costs_a_fixed_number_of_statements_whatever_the_number_of_certifications(): void
    {
        $area = $this->areaOf($this->app->make(AreaFixture::class)->area()->id);
        [$few] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$many] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->grantTo($few, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $this->grantTo($few, $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area));
        foreach (range(1, 4) as $n) {
            $this->grantTo($many, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
            $this->grantTo($many, $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area));
            $teachers = $this->carrying([Permission::CertificationsCertificationHoldingCreate], PermissionsWithin::Course);
            $this->courseTaughtBy($teachers);
            $this->grantTo($many, $teachers);
        }
        $this->grantTo($few, $teachers);
        $holdings = $this->app->make(RoleHoldings::class);

        $count = function (int $personKey) use ($holdings): int {
            $statements = 0;
            DB::listen(static function () use (&$statements): void {
                $statements++;
            });
            $holdings->of($personKey);

            return $statements;
        };

        $this->assertSame($count($few->id), $count($many->id));
        $this->assertCount(12, $holdings->of($many->id)->certifications, 'Every certification is read.');
    }

    public function test_while_the_migration_is_pending_a_person_holds_what_their_roles_give_inside_a_transaction_too(): void
    {
        [$holder] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $holding = $this->grantTo($holder, $this->carrying([Permission::CertificationsCertificationView]));
        $this->assertTrue($this->app->make(RoleHoldings::class)->of($holder->id)->gives(Permission::CertificationsCertificationView));
        $caller = $this->callerNow($holder);
        $pending = [RoleHoldings::class, CertificationSources::class, HeldCertificationSources::class, PermissionsColumns::class, Certifications::class, HoldingUses::class, PermissionFunction::class];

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
            $held = $this->app->make(RoleHoldings::class)->of($holder->id);
            $this->assertTrue($held->gives(Permission::MembersPersonView), 'The roles still give.');
            $this->assertFalse($held->gives(Permission::CertificationsCertificationView), 'A certification gives nothing yet.');
            $this->assertTrue($this->answers()->forOperation($caller, Permission::MembersPersonView));
            $this->assertNotContains($holder->id, array_map(static fn (PermissionHolding $listed): int => $listed->person->id, $this->app->make(RoleHoldings::class)->holders(Permission::CertificationsCertificationView)), 'Nobody holds it through a certification yet.');
            $this->app->make(HoldingUses::class)->stamp($holder->publicId(), [HoldingRef::certificationHolding($holding->id)]);
            $this->assertInstanceOf(Certification::class, $this->carryingNothingYet(), 'A certification is still made.');
            $this->assertGreaterThan(0, DB::table('people')->count(), 'The transaction around them is still usable.');
        } finally {
            DB::rollBack();
            foreach ($pending as $service) {
                $this->app->forgetInstance($service);
            }
        }
    }

    /**
     * An area with one inside it, and a sibling of the first.
     *
     * @return array{0: Area, 1: Area, 2: Area}
     */
    private function areas(): array
    {
        $fixture = $this->app->make(AreaFixture::class);
        $top = $fixture->area();
        $inside = $fixture->area('Area inside', $top);

        return [$this->areaOf($top->id), $this->areaOf($inside->id), $this->areaOf($fixture->area('Area beside')->id)];
    }

    /**
     * A certification made through its service, carrying nothing.
     */
    private function carryingNothingYet(): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationFacts('Certification '.bin2hex(random_bytes(6)), '', null, null, 0, 0, [RenewalMethod::Grant], null, null, true));
    }

    /**
     * An area by its public id.
     *
     * @param  string  $id  The area's public id.
     */
    private function areaOf(string $id): Area
    {
        return $this->app->make(Areas::class)->record($id) ?? throw new \LogicException('The area is on record.');
    }

    /**
     * The certifications part's answer, logging to a logger of the test's own.
     *
     * @param  ?MemoryLogger  $log  Where it logs; one of its own when null.
     */
    private function sources(?MemoryLogger $log = null): CertificationSources
    {
        return new CertificationSources($this->app->make(CertificationStandings::class), $this->app->make(MembershipDays::class), $this->app->make(ConnectionResolverInterface::class), $log ?? new MemoryLogger);
    }
}
