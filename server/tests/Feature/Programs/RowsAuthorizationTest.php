<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Programs\RosterScope;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Certifications\Certifications;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\RoleDefinition;

/**
 * The rows of a list a caller reaches (docs/design.md PRM-5, PRM-15, API-5), the list form of a record
 * type's read rule, through the list of certification holdings: a role limited to a program reaches a
 * holding of a certification the program grants or refreshes only where its holder is the program's student,
 * both together, and only while the holder is on the program's list of instructors; the rows are cut in the
 * query, so the page holds no row of another; the single read of a holding and the list of one person's
 * holdings agree with the list. A caller
 * who holds the permission for every record reaches every row. The clock stands still.
 */
final class RowsAuthorizationTest extends StudentsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_program_limit_reaches_a_holding_only_where_it_is_under_the_program_and_its_holder_is_a_student(): void
    {
        [$program, , $orientation, $guide] = $this->guided();
        $refresher = $this->app->make(Certifications::class)->create(new CertificationDetails('Refresher '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], null, $program));
        $other = $this->app->make(Certifications::class)->create(new CertificationDetails('Elsewhere '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], null, null));
        $student = $this->member(null);
        $completed = $this->member(null);
        $this->holds($completed, $orientation);
        foreach ([$student, $completed] as $person) {
            $this->holds($person, $refresher);
            $this->holds($person, $other);
        }
        $as = $this->live($guide);

        $listed = $this->listedHoldings($as);

        $this->assertSame([$this->holdingOf($student, $refresher)], $listed, 'Only the student\'s holding of the program\'s certification.');
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$this->holdingOf($student, $refresher), headers: $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/certificationHoldings/'.$this->holdingOf($completed, $refresher), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $ofStudent = (array) $this->callOperation('GET', '/api/v1/people/'.$student->public_id.'/certificationHoldings?limit=50', headers: $as)->assertStatus(200)->json('items');
        $this->assertSame([$this->holdingOf($student, $refresher)], array_column($ofStudent, 'id'), 'The student\'s own list gives what the list of holdings gives, and not their holding of another certification.');
    }

    public function test_a_holder_taken_off_the_programs_list_reaches_no_row_by_its_limit(): void
    {
        [$program, , , $guide] = $this->guided();
        $refresher = $this->app->make(Certifications::class)->create(new CertificationDetails('Refresher '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], null, $program));
        $student = $this->member(null);
        $this->holds($student, $refresher);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Program holdings '.bin2hex(random_bytes(3)), [Permission::CertificationsCertificationHoldingView]));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($guide, $role, null, ActedBy::system(), new GrantLimit(HoldingLimitType::Program, $program->public_id)));
        $this->assertCount(1, $this->listedHoldings($this->live($guide)));

        $this->unlisted($program, $guide);

        $this->assertSame([], $this->listedHoldings($this->live($guide)), 'The role limited to the program still stands, and reaches no student.');
    }

    public function test_a_caller_who_holds_the_permission_for_every_record_reaches_every_row(): void
    {
        [$program] = $this->guided();
        $refresher = $this->app->make(Certifications::class)->create(new CertificationDetails('Refresher '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], null, $program));
        $people = [$this->member(null), $this->member(null)];
        foreach ($people as $person) {
            $this->holds($person, $refresher);
        }
        $admin = $this->member(null);
        $this->grantPermissionsTo($admin, [Permission::CertificationsCertificationHoldingView]);

        $listed = $this->listedHoldings($this->live($admin), '&certificationId='.$refresher->public_id);

        $this->assertEqualsCanonicalizing(array_map(fn (Person $person): string => $this->holdingOf($person, $refresher), $people), $listed);
    }

    /**
     * A guide on a program whose roster scope is `notCompleted`, teaching a session of it and so on its list, whose
     * instructor certification carries, within the program, the reading of holdings within the program.
     *
     * @return array{0: Program, 1: Session, 2: Certification, 3: Person}
     */
    private function guided(): array
    {
        [$session, $program, $orientation] = $this->scopedClass(RosterScope::NotCompleted);
        $guide = $this->member(null);
        $this->teach($session, [$guide]);
        $this->carries($program, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingView]);

        return [$program, $session, $orientation, $guide];
    }

    /**
     * The ids of the holdings the list gives a caller.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  More of the query.
     * @return list<string>
     */
    private function listedHoldings(array $as, string $query = ''): array
    {
        $items = (array) $this->callOperation('GET', '/api/v1/certificationHoldings?limit=200'.$query, headers: $as)->assertStatus(200)->json('items');

        return array_values(array_map(static fn (mixed $item): string => is_array($item) ? (string) $item['id'] : '', $items));
    }

    /**
     * The id of a person's holding of a certification.
     *
     * @param  Person  $person  The holder.
     * @param  Certification  $certification  The certification.
     */
    private function holdingOf(Person $person, Certification $certification): string
    {
        return (string) $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->value('public_id');
    }
}
