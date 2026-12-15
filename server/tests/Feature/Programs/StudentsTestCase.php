<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Permissions\GrantedWithin;
use App\Enums\Programs\RosterScope;
use App\Enums\Requirements\RequirementType;
use App\Enums\SignIn\SignInFactor;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\MembershipDays;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Requirements\RequirementToSet;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;

/**
 * The base of the tests of whom a program's instructors see (docs/design.md EVT-1, PRM-5, PRM-15): classes
 * of programs that grant a certification, with their roster scope, instructors signed in with their second
 * factor live or not, and the people of each case. Every person is the test's own, so a test reads only
 * what it made.
 */
abstract class StudentsTestCase extends AttendanceTestCase
{
    /**
     * A class of a new program that grants a certification of its own, with the program's roster scope.
     *
     * @param  RosterScope  $scope  The program's roster scope.
     * @param  bool  $idCheck  Whether what it grants lists the ID check among its own requirements.
     * @return array{0: Session, 1: Program, 2: Certification}
     */
    protected function scopedClass(RosterScope $scope, bool $idCheck = false): array
    {
        $session = $this->aClass();
        $program = $this->programOf($session);
        $certification = $this->app->make(Certifications::class)->create(new CertificationDetails('Sample completion '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], $program, null, requirements: $idCheck ? [new RequirementToSet(RequirementType::IdentityCheck)] : []));
        $this->scope($program, $scope);

        return [$session, $program, $certification];
    }

    /**
     * Set a program's roster scope, as the programs part does.
     *
     * @param  Program  $program  The program.
     * @param  RosterScope  $scope  Its roster scope.
     */
    protected function scope(Program $program, RosterScope $scope): void
    {
        $changed = $this->app->make(Programs::class)->change($program, new ProgramChange(null, null, null, false, null, false, null, null, rosterScope: $scope));
        $this->assertInstanceOf(Program::class, $changed);
    }

    /**
     * Put a person on a program's list of instructors, which grants its instructor certification.
     *
     * @param  Program  $program  The program.
     * @param  Person  $person  The person.
     */
    protected function listed(Program $program, Person $person): void
    {
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
    }

    /**
     * Take a person off a program's list of instructors by revoking their holding of its instructor
     * certification.
     *
     * @param  Program  $program  The program.
     * @param  Person  $person  The person.
     */
    protected function unlisted(Program $program, Person $person): void
    {
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $this->stored(Program::class)->whereKey($program->id)->sole()->instructor_certification_id)->whereNull('revoked_at')->sole();
        $this->assertInstanceOf(CertificationHolding::class, $holding);
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Sample reason.');
    }

    /**
     * Grant a person a certification from today, as the import does, which asks no ID check.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    protected function holds(Person $person, Certification $certification): void
    {
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($person, $certification, $this->app->make(MembershipDays::class)->today()));
    }

    /**
     * Have a program's instructor certification carry permissions within the program, as a system admin sets them.
     *
     * @param  Program  $program  The program, with an instructor on its list.
     * @param  list<Permission>  $permissions  The permissions it carries.
     */
    protected function carries(Program $program, array $permissions): void
    {
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->sole()->instructor_certification_id)->sole();
        $set = $this->app->make(CertificationPermissions::class)->set($certification, new CertificationPermissionSet($permissions, GrantedWithin::Program), ActedBy::system());
        $this->assertNotInstanceOf(Refusal::class, $set);
    }

    /**
     * A person signed in with a second factor just proven, so their relationships and roles count.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    protected function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * A person signed in with no second factor proven in the session.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    protected function notLive(Person $person): array
    {
        return $this->callers->signedIn($person, null, false)['headers'];
    }

    /**
     * A personal token of a person who has an authenticator app set up, so it holds their powers.
     *
     * @param  Person  $person  The person, with a sign-in.
     * @param  list<TokenScope>  $scopes  What it may do, as its person chose; everything by default.
     * @return array<string, string> The header that carries the token.
     */
    protected function personalToken(Person $person, array $scopes = [TokenScope::Everything]): array
    {
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));

        return $this->callers->withPersonalToken($person, $scopes)['headers'];
    }

    /**
     * Read a person, as a caller.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  Anything the read takes, as a query.
     * @return TestResponse<Response>
     */
    protected function readPerson(Person $person, array $as, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.($query === '' ? '' : '?'.$query), headers: $as);
    }

    /**
     * The ids the list of people answers a caller, kept to the test's own people. Every page is read: the
     * tests of one run share one database, so the test's people need not be on the first page.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  list<Person>  $among  The test's people.
     * @param  string  $query  The list's query.
     * @return list<string> In the list's order.
     */
    protected function listedIds(array $as, array $among, string $query = ''): array
    {
        $ids = array_map(static fn (Person $person): string => $person->public_id, $among);
        $found = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/people?limit=100'.($query === '' ? '' : '&'.$query).($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                if (is_array($item) && in_array((string) $item['id'], $ids, true)) {
                    $found[] = (string) $item['id'];
                }
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $found;
    }

    /**
     * The ids of some people.
     *
     * @param  Person  ...$people  The people.
     * @return list<string>
     */
    protected static function ids(Person ...$people): array
    {
        return array_values(array_map(static fn (Person $person): string => $person->public_id, $people));
    }
}
