<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermission;
use App\Models\People\Person;
use App\Services\Areas\Areas;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Certifications\CertificationStatuses;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\GrantUses;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Programs\Programs;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Permissions\CertificationGrantSource;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\PermissionGrant;
use App\Support\Permissions\PermissionHolderGrants;
use Database\Fixtures\AreaFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\MemoryLogger;
use Tests\Support\Permissions\GrantedToRoles;

/**
 * A permission held through a certification (docs/design.md PRM-1, PRM-3, PRM-5, CERT-2, CERT-6, CERT-9):
 * what a holding gives everywhere and within its area or its program, through the same answer a role's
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

        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView));
        $this->assertTrue($this->getAuthorizer()->checkAllRecords($this->callerNow($holder), Permission::MembersPersonListView), 'Everywhere is every record.');
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MoneyPaymentView), 'It gives only what it carries.');
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($other), Permission::MembersPersonListView), 'A certification that carries nothing gives nothing.');
        $this->assertFalse($this->app->make(RoleGrantReader::class)->of($other->id)->hasAnySource());
        $this->assertTrue($this->app->make(RoleGrantReader::class)->of($holder->id)->hasAnySource());
    }

    public function test_a_certification_within_its_area_reaches_that_area_and_those_inside_it_and_not_a_sibling(): void
    {
        [$areas, $inside, $sibling] = $this->areas();
        [$holder] = $this->signedIn();
        $this->grantTo($holder, $this->carrying([Permission::AccessAreaView, Permission::MembersPersonIdentify, Permission::MembersPersonListView], PermissionsWithin::Area, $areas));
        $answers = $this->getAuthorizer();
        $caller = $this->callerNow($holder);

        $this->assertTrue($answers->checkRecord($caller, Permission::AccessAreaView, $areas), 'Its own area.');
        $this->assertTrue($answers->checkRecord($caller, Permission::AccessAreaView, $inside), 'An area inside it.');
        $this->assertRefusedWith('permissionMissing', $answers->checkRecord($caller, Permission::AccessAreaView, $sibling), 'A sibling area is refused to it.');
        $this->assertRefusedWith('permissionMissing', $answers->checkAllRecords($caller, Permission::AccessAreaView), 'A limit never gives a permission for every record.');
        $this->assertRefusedWith('permissionMissing', $answers->checkOperation($caller, Permission::MembersPersonListView), 'A permission that may not be limited to an area gives nothing within one.');
        $this->assertSame([$areas->public_id], $answers->listLimitedRecordIds($caller, Permission::AccessAreaView, HoldingLimitType::Area));
    }

    public function test_a_certification_within_its_program_reaches_what_its_program_grants_or_refreshes(): void
    {
        $teachers = $this->carrying([Permission::CertificationsCertificationHoldingCreate], PermissionsWithin::Program);
        $program = $this->programTaughtBy($teachers);
        $granted = $this->carrying([], program: $program);
        $refreshed = $this->carrying([], refresher: $program);
        $elsewhere = $this->carrying([], program: $this->programTaughtBy(null));
        [$holder] = $this->signedIn();
        $this->grantTo($holder, $teachers);
        $answers = $this->getAuthorizer();
        $caller = $this->callerNow($holder);

        $this->assertTrue($answers->checkRecord($caller, Permission::CertificationsCertificationHoldingCreate, $granted), 'What its program grants.');
        $this->assertTrue($answers->checkRecord($caller, Permission::CertificationsCertificationHoldingCreate, $refreshed), 'What its program refreshes.');
        $this->assertRefusedWith('permissionMissing', $answers->checkRecord($caller, Permission::CertificationsCertificationHoldingCreate, $elsewhere), 'What another program grants is refused to it.');
        $this->assertRefusedWith('permissionMissing', $answers->checkOperation($caller, Permission::MembersPersonView), 'A permission that may not be limited to a program gives nothing within one.');
        $this->assertSame([$program->public_id], $answers->listLimitedRecordIds($caller, Permission::CertificationsCertificationHoldingCreate, HoldingLimitType::Program));
    }

    public function test_a_holding_gives_while_current_or_due_and_stops_at_the_next_call_once_expired_and_gives_again_on_renewal(): void
    {
        $start = now()->toImmutable();
        [$holder] = $this->signedIn();
        $certification = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS);
        $this->grantTo($holder, $certification);

        $this->travelTo($start->addDays(self::VALIDITY_DAYS - 2));
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'Due for renewal counts.');
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'Expired, though still renewable, does not count.');
        $this->grantTo($holder, $certification);
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'A renewal gives it again at the next call.');
    }

    public function test_a_lapsed_a_revoked_and_a_deleted_certification_give_nothing(): void
    {
        $start = now()->toImmutable();
        [$lapses] = $this->signedIn();
        [$revoked] = $this->signedIn();
        [$deleted] = $this->signedIn();
        $this->grantTo($lapses, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS));
        $holderGrants = $this->grantTo($revoked, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $retiring = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->grantTo($deleted, $retiring);
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($revoked), Permission::MembersPersonListView));

        $this->revoke($holderGrants);
        $this->app->make(Certifications::class)->delete($retiring);
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + self::RENEWABLE_DAYS + 1));

        foreach (['lapsed' => $lapses, 'revoked' => $revoked, 'deleted' => $deleted] as $what => $person) {
            $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($person), Permission::MembersPersonListView), "A {$what} certification gives nothing.");
            $this->assertFalse($this->app->make(RoleGrantReader::class)->of($person->id)->hasAnySource(), "A {$what} certification is no source.");
        }
    }

    public function test_a_limit_whose_record_is_gone_gives_nothing_and_is_logged(): void
    {
        $fixture = $this->app->make(AreaFixture::class);
        $areaDetails = $fixture->area();
        $area = $this->areaOf($areaDetails->id);
        $byArea = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area);
        $noArea = $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area);
        $byProgram = $this->carrying([Permission::CertificationsCertificationHoldingCreate], PermissionsWithin::Program);
        $program = $this->programTaughtBy($byProgram);
        [$holder] = $this->signedIn();
        foreach ([$byArea, $noArea, $byProgram] as $certification) {
            $this->grantTo($holder, $certification);
        }
        $this->assertNotSame([], $this->sources()->listGrants($byArea), 'Its area stands.');
        $this->assertNotSame([], $this->sources()->listGrants($byProgram), 'Its program stands.');

        $fixture->retireStillNamed($areaDetails);
        $this->app->make(Programs::class)->retire($program);
        $log = new MemoryLogger;
        $sources = $this->sources($log);

        foreach (['the area retired' => $byArea, 'managed from no area' => $noArea, 'the program retired' => $byProgram] as $what => $certification) {
            $this->assertSame([], $sources->listGrants($certification->refresh()), "With {$what}, it gives nothing.");
        }
        $this->assertCount(3, array_filter($log->entries(), static fn (array $entry): bool => str_contains($entry['message'], 'whose record is gone')), 'Each is logged.');
        $this->assertSame([], $this->app->make(RoleGrantReader::class)->of($holder->id)->limited, 'The holder is given nothing under any of them.');
    }

    public function test_a_permission_the_catalogue_no_longer_holds_and_the_global_admin_permission_give_nothing(): void
    {
        [$holder] = $this->signedIn();
        $certification = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        DB::transaction(static function () use ($certification): void {
            // Rows no service writes: a key renamed in the code since, and the one permission a certification never carries.
            (new CertificationPermission(['certification_id' => $certification->id, 'permission' => 'members.renamedSince']))->save();
            (new CertificationPermission(['certification_id' => $certification->id, 'permission' => Permission::SystemGlobalAdmin->value]))->save();
        });
        $this->grantTo($holder, $certification);
        $log = new MemoryLogger;

        $given = array_map(static fn (PermissionGrant $grant): Permission => $grant->permission, $this->sources($log)->listGrants($certification));
        $this->assertSame([Permission::MembersPersonIdentify, Permission::MembersPersonListView], $given, 'It gives what it carries, and neither row.');
        $this->assertCount(2, $log->messages('warning'), 'Both are logged.');
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'What else it carries still gives.');
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MoneyPaymentView), 'It gives nobody every permission.');
        $this->assertNotContains($holder->id, $this->app->make(RoleGrantReader::class)->lastingSystemAdmins());
        $this->assertNotContains($holder->id, array_map(static fn (PermissionHolderGrants $holderGrants): int => $holderGrants->person->id, $this->app->make(RoleGrantReader::class)->listHolders(Permission::SystemGlobalAdmin)));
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
        foreach ($this->app->make(RoleGrantReader::class)->listHolders(Permission::AccessAreaView) as $holderGrants) {
            $holders[$holderGrants->person->id] = $holderGrants;
        }

        $this->assertSame([$everywhere->id], array_map(static fn (CertificationGrantSource $given): int => $given->certification->id, $holders[$whole->id]->certifications));
        $this->assertSame([], $holders[$whole->id]->limitedTo, 'Held everywhere.');
        $this->assertSame([], $holders[$whole->id]->roles);
        $this->assertSame([$within->id], array_map(static fn (CertificationGrantSource $given): int => $given->certification->id, $holders[$limited->id]->certifications));
        $this->assertEquals([new GrantLimit(HoldingLimitType::Area, $area->public_id)], $holders[$limited->id]->limitedTo);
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
        $holderGrants = $this->grantTo($holder, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $stamp = static fn (): ?string => DB::table('certification_holding_uses')->where('certification_holding_id', $holderGrants->id)->value('last_used_at');

        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView));
        $first = $stamp();
        $this->assertNotNull($first, 'The holding that gave it is stamped.');
        $this->travelTo($start->addMinutes(30));
        $this->app->forgetInstance(GrantUses::class);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView));
        $this->assertSame($first, $stamp(), 'Within the hour the stamp stands.');
        $this->travelTo($start->addMinutes(61));
        $this->app->forgetInstance(GrantUses::class);
        $this->app->forgetInstance(PermissionFunction::class);
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView));
        $this->assertNotSame($first, $stamp(), 'After the hour it is stamped again.');
    }

    public function test_a_certification_never_counts_as_the_role_held(): void
    {
        $permissions = [Permission::MembersPersonIdentify, Permission::MembersPersonListView];
        [$byRole] = $this->signedIn($permissions);
        [$certified] = $this->signedIn();
        $this->grantTo($certified, $this->carrying($permissions));
        $role = $this->app->make(RoleGrantReader::class)->of($byRole->id)->roles[0];
        $held = $this->app->make(RoleGrantReader::class)->of($certified->id);

        $this->assertSame([], $held->roles);
        $this->assertSame([], $held->listWholeRoles());
        $this->assertSame([], $held->whole);
        $this->assertSame([], $held->listGrantsForRoles([$role]));
        $this->assertNotContains($certified->id, array_map(static fn (Person $person): int => $person->id, $this->app->make(PeopleSets::class)->people(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id))), 'Not in the set of a role\'s holders.');
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($certified), Permission::SystemTaskMineView), 'Not a worker of a task list given to a role.');
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($byRole), Permission::SystemTaskMineView), 'A role held is.');
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkRecord($this->callerNow($certified), Permission::SystemTaskMineView, new GrantedToRoles([$role->id])), 'A record given to a role is not reached.');
        $this->assertNotContains($certified->id, $this->app->make(RoleGrantReader::class)->lastingSystemAdmins());
    }

    public function test_reading_what_a_person_holds_costs_a_fixed_number_of_statements_whatever_the_number_of_certifications(): void
    {
        $area = $this->areaOf($this->app->make(AreaFixture::class)->area()->id);
        [$few] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [$many] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->grantTo($few, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
        $this->grantTo($few, $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area));
        foreach (range(1, 4) as $n) {
            $this->grantTo($many, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]));
            $this->grantTo($many, $this->carrying([Permission::AccessAreaView], PermissionsWithin::Area, $area));
            $teachers = $this->carrying([Permission::CertificationsCertificationHoldingCreate], PermissionsWithin::Program);
            $this->programTaughtBy($teachers);
            $this->grantTo($many, $teachers);
        }
        $this->grantTo($few, $teachers);
        $holdings = $this->app->make(RoleGrantReader::class);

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
        return new CertificationSources($this->app->make(CertificationStatuses::class), $this->app->make(MembershipDays::class), $this->app->make(ConnectionResolverInterface::class), $log ?? new MemoryLogger);
    }
}
