<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Contracts\Programs\ProgramStudents;
use App\Enums\Programs\RosterScope;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Programs\Programs;
use App\Services\Programs\RosterScopeColumn;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * Who a student is (docs/design.md EVT-1, PRM-15), the one rule the programs part answers: a person
 * registered for a session of the program that the instructor teaches now, and, where the program's roster
 * scope is `notCompleted`, for an instructor on its list, every member in good standing who has not
 * completed it. Never one who completed it, one in grace or lapsed, or a nonmember; a program that grants
 * nothing reads as `registered`. The clock stands still in each test.
 */
final class ProgramStudentsTest extends StudentsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_registrant_of_a_class_taught_is_a_student_and_one_of_another_class_of_the_program_is_not(): void
    {
        [$taught, $program] = $this->scopedClass(RosterScope::Registered);
        $other = $this->aClass(programId: $program->public_id);
        $teacher = $this->member(null);
        $this->teach($taught, [$teacher]);
        $student = $this->registered($taught)->person_id;
        $elsewhere = $this->registered($other)->person_id;
        $member = $this->member(null)->id;

        $this->assertSame([$student], $this->among($teacher, [$student, $elsewhere, $member]));
        $this->assertSame([$student], $this->among($teacher, [$student, $elsewhere, $member], $program->id), 'The same through the one program.');
    }

    public function test_with_not_completed_a_listed_instructor_sees_members_in_good_standing_who_have_not_completed_it(): void
    {
        [, $program, $certification] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->listed($program, $instructor);
        $waiting = $this->member(null);
        $completed = $this->member(null);
        $this->holds($completed, $certification);
        $grace = $this->stored(Person::class)->whereKey($this->fixture->inGrace()->person_id)->sole();
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->sole();
        $nonmember = $this->people->withSignIn();

        $this->assertSame([$waiting->id], $this->among($instructor, [$waiting->id, $completed->id, $grace->id, $lapsed->id, $nonmember->id]));
    }

    public function test_an_instructor_of_a_class_taken_off_the_list_sees_only_their_classes_registrants(): void
    {
        [$session, $program] = $this->scopedClass(RosterScope::NotCompleted);
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        $registrant = $this->registered($session)->person_id;
        $waiting = $this->member(null)->id;
        $this->assertSame([$registrant, $waiting], $this->among($teacher, [$registrant, $waiting]), 'On the list, both.');

        $this->unlisted($program, $teacher);

        $this->assertSame([$registrant], $this->among($teacher, [$registrant, $waiting]));
    }

    public function test_a_program_that_grants_nothing_reads_as_registered(): void
    {
        $session = $this->aClass();
        $program = $this->programOf($session);
        $this->scope($program, RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        $registrant = $this->registered($session)->person_id;
        $member = $this->member(null)->id;

        $this->assertSame([$registrant], $this->among($instructor, [$registrant, $member]));
    }

    public function test_a_person_whose_registration_is_canceled_is_no_student_of_the_class_instructor(): void
    {
        [$taught, $program] = $this->scopedClass(RosterScope::Registered);
        $teacher = $this->member(null);
        $this->teach($taught, [$teacher]);
        $kept = $this->registered($taught);
        $canceled = $this->registered($taught);
        $person = $this->stored(Person::class)->whereKey($canceled->person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->assertSame([$kept->person_id, $canceled->person_id], $this->among($teacher, [$kept->person_id, $canceled->person_id]), 'Both hold a seat before one cancels.');

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Registrations::class)->cancel($canceled, ActedBy::person($person), false, 'Cannot come.'));

        $this->assertSame([$kept->person_id], $this->among($teacher, [$kept->person_id, $canceled->person_id]));
        $this->assertSame([$kept->person_id], $this->among($teacher, [$kept->person_id, $canceled->person_id], $program->id), 'The same through the one program.');
    }

    public function test_a_retired_program_reads_as_registered(): void
    {
        [$session, $program] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->listed($program, $instructor);
        $this->teach($session, [$instructor]);
        $registrant = $this->registered($session)->person_id;
        $waiting = $this->member(null)->id;
        $this->assertSame([$registrant, $waiting], $this->among($instructor, [$registrant, $waiting]), 'Before it is retired, both.');

        $this->app->make(Programs::class)->retire($program);

        $this->assertSame([$registrant], $this->among($instructor, [$registrant, $waiting]));
    }

    public function test_while_the_migration_is_pending_every_program_reads_as_registered(): void
    {
        [$session, $program] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        $registrant = $this->registered($session)->person_id;
        $member = $this->member(null)->id;
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE programs DROP COLUMN roster_scope');
            });
            $this->swap(RosterScopeColumn::class, new RosterScopeColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(ProgramStudents::class);
            $this->app->forgetInstance(Programs::class);

            $this->assertSame([$registrant], $this->among($instructor, [$registrant, $member], $program->id));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Which of some people are an instructor's students, by the programs part's answer, in the order given.
     *
     * @param  Person  $instructor  The instructor.
     * @param  list<int>  $people  The people's row keys.
     * @param  ?int  $programKey  The program; null for every program.
     * @return list<int>
     */
    private function among(Person $instructor, array $people, ?int $programKey = null): array
    {
        $found = $this->app->make(ProgramStudents::class)->listStudents($instructor->id, $people, $programKey);

        return array_values(array_filter($people, static fn (int $key): bool => in_array($key, $found, true)));
    }
}
