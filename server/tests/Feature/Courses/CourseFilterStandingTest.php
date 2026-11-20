<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\RosterScope;
use Illuminate\Testing\TestResponse;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The list of people kept to a course that tells who is in good standing (docs/design.md EVT-1, API-5,
 * SEC-10): a course whose roster scope is `notCompleted` keeps a caller who lists everyone to its
 * registrants and the members in good standing who have not completed it, so naming it asks what a filter
 * on standing asks, members.membership.view, and a caller without it is refused naming it; a course seen
 * by its registrants alone asks nothing more; and an instructor of the course, who sees those members by its
 * setting, is not asked it. The list of a person's neighbors asks it the same way.
 */
final class CourseFilterStandingTest extends StudentsTestCase
{
    public function test_a_caller_who_may_not_see_standing_is_refused_a_course_that_tells_it_and_an_instructor_of_it_is_answered(): void
    {
        [$event, $notCompleted] = $this->scopedClass(RosterScope::NotCompleted);
        [, $registered] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $someone = $this->member(null);
        $key = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonList, Permission::MembersPersonView]);
        $list = fn (string $courseId, array $as): TestResponse => $this->callOperation('GET', '/api/v1/people?course='.$courseId, headers: $as);

        $list($notCompleted->public_id, KeysAlone::headers($key))->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersMembershipView->value);
        $this->callOperation('GET', '/api/v1/people/'.$someone->public_id.'/neighbors?course='.$notCompleted->public_id, headers: KeysAlone::headers($key))->assertStatus(403)
            ->assertJsonPath('error.permission', Permission::MembersMembershipView->value);
        $list($registered->public_id, KeysAlone::headers($key))->assertStatus(200);
        $list($notCompleted->public_id, $this->live($instructor))->assertStatus(200);

        $seesStanding = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonList, Permission::MembersPersonView, Permission::MembersMembershipView]);
        $list($notCompleted->public_id, KeysAlone::headers($seesStanding))->assertStatus(200);
    }
}
