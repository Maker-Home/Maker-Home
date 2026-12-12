<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Permissions\PathPersonIds;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Database\Fixtures\CallerFixture;

/**
 * Whether a caller teaches the class a record a path names is of (docs/design.md EVT-11, PRM-15, R129),
 * the question by which a class's roster names each person on it to its instructors: true for a
 * registration of a class the caller teaches, by a permission the relationship `instructor` gives, and
 * false for a person's own record, for a class they do not teach, for a personal token, and for a
 * permission the relationship does not give.
 */
final class TeachesClassOfTest extends AttendanceTestCase
{
    public function test_only_a_registration_of_a_class_taught_by_a_permission_the_relationship_gives_with_a_token_that_lets_it_count(): void
    {
        $event = $this->aClass();
        $other = $this->aClass();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        $elsewhere = $this->registered($other);
        $persons = $this->app->make(PathPersonIds::class);
        $callers = $this->app->make(CallerFixture::class);
        $caller = $callers->caller($teacher);

        $this->assertTrue($persons->isInstructorOf($caller, Permission::EventsEventAttendanceMineEdit, $registration));
        $this->assertFalse($persons->isInstructorOf($caller, Permission::EventsEventAttendanceMineEdit, $this->stored(Person::class)->whereKey($registration->person_id)->sole()), 'A person\'s record is no class\'s.');
        $this->assertFalse($persons->isInstructorOf($caller, Permission::EventsEventAttendanceMineEdit, $elsewhere), 'A class not taught.');
        $this->assertTrue($persons->isInstructorOf($callers->personalTokenCaller($teacher), Permission::EventsEventAttendanceMineEdit, $registration), 'A personal token of the teacher, as the teacher.');
        $this->assertFalse($persons->isInstructorOf($caller, Permission::MembersPersonView, $registration), 'A permission the relationship does not give.');
        foreach ([Permission::MembersIdentityCheckCreate, Permission::MembersPrivatePhotoEdit] as $permission) {
            $this->assertFalse($persons->isInstructorOf($caller, $permission, $registration), "The relationship gives no {$permission->value}: a role alone does.");
        }
    }
}
