<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GrantedWithin;
use App\Enums\SignIn\SignInFactor;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Registrations\RegistrationResources;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Whether each person on the roster of a class has completed its program (docs/design.md EVT-1, MEM-22,
 * CERT-3): holds, counting now, every certification the program grants. It is given to a caller who may view
 * the holdings of each of them, a holding limited to the program counting, an instructor whose program's
 * instructor certification carries that within the program among them, and left out for anyone else: a
 * reader of the roster without it, an instructor by the class alone, and a holder limited to another
 * program. It is read in the same statements for one registrant and for four. The clock stands still.
 */
final class RosterProgramCompletedTest extends AttendanceTestCase
{
    private const array ROSTER = [Permission::EventsRosterView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_reader_of_the_holdings_reads_who_completed_the_program(): void
    {
        [$session, $granted, $people] = $this->ground();
        [, $as] = $this->signedIn([...self::ROSTER, Permission::CertificationsCertificationHoldingView]);

        $this->assertSame(['completed' => true, 'lacking' => false], $this->read($session, $people, $as));
        $this->holds($people['lacking'], $granted);
        $this->assertTrue($this->read($session, $people, $as)['lacking'], 'True once it is granted.');
    }

    public function test_an_instructor_whose_program_certification_carries_holdings_at_view_is_given_it(): void
    {
        [$session, , $people] = $this->ground();
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        $as = $this->live($teacher);
        $this->assertSame(['completed' => null, 'lacking' => null], $this->read($session, $people, $as), 'Not by the class alone.');
        $program = $this->programOf($session);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->sole()->instructor_certification_id)->sole();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationPermissions::class)->set($certification, new CertificationPermissionSet([Permission::CertificationsCertificationHoldingView], GrantedWithin::Program), ActedBy::system()));

        $this->assertSame(['completed' => true, 'lacking' => false], $this->read($session, $people, $this->live($teacher)));
    }

    public function test_a_reader_without_it_and_a_holder_limited_to_another_program_are_given_none(): void
    {
        [$session, , $people] = $this->ground();
        [, $reader] = $this->signedIn(self::ROSTER);
        [$limited, $limitedAs] = $this->signedIn(self::ROSTER);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited '.$this->ids->next()->value, [Permission::CertificationsCertificationHoldingView]));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($limited, $role, null, ActedBy::system(), new GrantLimit(HoldingLimitType::Program, $this->programOf($this->aClass())->public_id)));

        $this->assertSame(['completed' => null, 'lacking' => null], $this->read($session, $people, $reader));
        $this->assertSame(['completed' => null, 'lacking' => null], $this->read($session, $people, $limitedAs));
    }

    public function test_it_is_read_in_the_same_statements_for_one_registrant_and_for_four(): void
    {
        [$session] = $this->ground();
        $this->registered($session);
        $this->registered($session);
        $alone = $this->aClass(programId: $this->programOf($session)->public_id);
        $one = [$this->registered($alone)];
        $four = array_values($this->stored(Registration::class)->where('session_id', $session->id)->orderBy('id')->get()->all());
        [$reader] = $this->signedIn([...self::ROSTER, Permission::CertificationsCertificationHoldingView]);
        $caller = $this->callers->caller($reader);
        $resources = $this->app->make(RegistrationResources::class);
        $resources->registrants($session, $four, true, $caller);

        $this->assertCount(4, $four);
        $this->assertSame(
            $this->statementsOf(static fn (): mixed => $resources->registrants($alone, $one, true, $caller)),
            $this->statementsOf(static fn (): mixed => $resources->registrants($session, $four, true, $caller)),
        );
    }

    /**
     * A session of a program that grants a certification, with two people on its roster: one who holds it
     * and one who does not.
     *
     * @return array{0: Session, 1: Certification, 2: array<string, Person>}
     */
    private function ground(): array
    {
        $session = $this->aClass();
        $granted = $this->certificationOf($this->programOf($session));
        $people = ['completed' => $this->member(null), 'lacking' => $this->member(null)];
        $this->holds($people['completed'], $granted);
        foreach ($people as $person) {
            $this->registered($session, $person);
        }

        return [$session, $granted, $people];
    }

    /**
     * Grant a person a certification from today, as the import does.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function holds(Person $person, Certification $certification): void
    {
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($person, $certification, $this->app->make(MembershipDays::class)->today()));
    }

    /**
     * What the roster gives the caller of each person: true or false, or null where the row carries no
     * `programCompleted`.
     *
     * @param  Session  $session  The class.
     * @param  array<string, Person>  $people  The people, by name.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, ?bool>
     */
    private function read(Session $session, array $people, array $as): array
    {
        $rows = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items') as $item) {
            if (is_array($item) && is_array($item['person'] ?? null)) {
                $rows[$item['person']['id']] = $item;
            }
        }
        $read = [];
        foreach ($people as $case => $person) {
            $this->assertArrayHasKey($person->public_id, $rows, "{$case} is on the roster.");
            $value = $rows[$person->public_id]['programCompleted'] ?? null;
            $this->assertTrue($value === null || is_bool($value));
            $read[$case] = $value;
        }

        return $read;
    }

    /**
     * A person signed in with a second factor just proven, so the relationship `instructor` and their
     * certification's permissions hold.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    private function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * How many statements a piece of work ran.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $work();

        return $count;
    }
}
