<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GivenWithin;
use App\Enums\SignIn\SignInFactor;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Registrations\RegistrationAnswers;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Whether each person on the roster of a class has completed its course (docs/design.md EVT-1, MEM-22,
 * CERT-3): holds, counting now, every certification the course grants. It is given to a caller who may view
 * the holdings of each of them, a holding limited to the course counting, an instructor whose course's
 * instructor certification carries that within the course among them, and left out for anyone else: a
 * reader of the roster without it, an instructor by the class alone, and a holder limited to another
 * course. It is read in the same statements for one registrant and for four. The clock stands still.
 */
final class RosterCourseCompletedTest extends AttendanceTestCase
{
    private const array ROSTER = [Permission::EventsEventRosterView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_reader_of_the_holdings_reads_who_completed_the_course(): void
    {
        [$event, $granted, $people] = $this->ground();
        [, $as] = $this->signedIn([...self::ROSTER, Permission::CertificationsCertificationHoldingView]);

        $this->assertSame(['completed' => true, 'lacking' => false], $this->read($event, $people, $as));
        $this->holds($people['lacking'], $granted);
        $this->assertTrue($this->read($event, $people, $as)['lacking'], 'True once it is granted.');
    }

    public function test_an_instructor_whose_course_certification_carries_holdings_at_view_is_given_it(): void
    {
        [$event, , $people] = $this->ground();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $as = $this->live($teacher);
        $this->assertSame(['completed' => null, 'lacking' => null], $this->read($event, $people, $as), 'Not by the class alone.');
        $course = $this->courseOf($event);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->sole()->instructor_certification_id)->sole();
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = $area === PermissionArea::Certifications ? Level::View : Level::None;
        }
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationPermissions::class)->set($certification, new CertificationPermissionSet(new AreaLevels($levels), [], GivenWithin::Course), ActedBy::system()));

        $this->assertSame(['completed' => true, 'lacking' => false], $this->read($event, $people, $this->live($teacher)));
    }

    public function test_a_reader_without_it_and_a_holder_limited_to_another_course_are_given_none(): void
    {
        [$event, , $people] = $this->ground();
        [, $reader] = $this->signedIn(self::ROSTER);
        [$limited, $limitedAs] = $this->signedIn(self::ROSTER);
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = $area === PermissionArea::Certifications ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($limited, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Course, $this->courseOf($this->aClass())->public_id)));

        $this->assertSame(['completed' => null, 'lacking' => null], $this->read($event, $people, $reader));
        $this->assertSame(['completed' => null, 'lacking' => null], $this->read($event, $people, $limitedAs));
    }

    public function test_it_is_read_in_the_same_statements_for_one_registrant_and_for_four(): void
    {
        [$event] = $this->ground();
        $this->registered($event);
        $this->registered($event);
        $alone = $this->aClass(courseId: $this->courseOf($event)->public_id);
        $one = [$this->registered($alone)];
        $four = array_values($this->stored(Registration::class)->where('event_id', $event->id)->orderBy('id')->get()->all());
        [$reader] = $this->signedIn([...self::ROSTER, Permission::CertificationsCertificationHoldingView]);
        $caller = $this->callers->caller($reader);
        $answers = $this->app->make(RegistrationAnswers::class);
        $answers->registrants($event, $four, true, $caller);

        $this->assertCount(4, $four);
        $this->assertSame(
            $this->statementsOf(static fn (): mixed => $answers->registrants($alone, $one, true, $caller)),
            $this->statementsOf(static fn (): mixed => $answers->registrants($event, $four, true, $caller)),
        );
    }

    /**
     * A class of a course that grants a certification, with two people on its roster: one who holds it
     * and one who does not.
     *
     * @return array{0: Event, 1: Certification, 2: array<string, Person>}
     */
    private function ground(): array
    {
        $event = $this->aClass();
        $granted = $this->certificationOf($this->courseOf($event));
        $people = ['completed' => $this->member(null), 'lacking' => $this->member(null)];
        $this->holds($people['completed'], $granted);
        foreach ($people as $person) {
            $this->registered($event, $person);
        }

        return [$event, $granted, $people];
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
     * `courseCompleted`.
     *
     * @param  Event  $event  The class.
     * @param  array<string, Person>  $people  The people, by name.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, ?bool>
     */
    private function read(Event $event, array $people, array $as): array
    {
        $rows = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items') as $item) {
            if (is_array($item) && is_array($item['person'] ?? null)) {
                $rows[$item['person']['id']] = $item;
            }
        }
        $read = [];
        foreach ($people as $case => $person) {
            $this->assertArrayHasKey($person->public_id, $rows, "{$case} is on the roster.");
            $value = $rows[$person->public_id]['courseCompleted'] ?? null;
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
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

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
