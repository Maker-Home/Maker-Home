<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Contracts\Events\CourseInstructorList;
use App\Enums\Catalogue\HookName;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\InstructorApplications\InstructorApplication;
use App\Services\Courses\CourseInstructors;
use App\Services\InstructorApplications\PersonOfInstructorApplication;
use App\Support\Courses\CourseSettings;
use App\Support\Notifications\RecordNames;

/**
 * The operations of instructor applications (docs/design.md EVT-41, CERT-11, SEC-10): a member applies to
 * teach a course that needs more instructors, with a few words on what they know; each refusal of the one
 * decision of who may apply is answered, and a course's `yours` says the same. The person lists their own
 * and an admin every one; the person withdraws theirs, and an admin declines one with a reason or accepts
 * it, which certifies the person to teach the course, makes its certification where it names none, and
 * makes them active for it. An application stays open whatever the course needs meanwhile, and stays open
 * when the course's certification requires an ID check the person lacks (CERT-15). Another person's id
 * is refused as one that names nobody.
 */
final class InstructorApplicationOperationsTest extends InstructorApplicationsTestCase
{
    public function test_a_member_applies_and_a_repeat_with_the_same_key_makes_no_second(): void
    {
        $course = $this->neededCourse();
        [$person, $as] = $this->member();
        $body = ['courseId' => $course->public_id, 'note' => 'I have used it for years.'];

        $made = $this->apply($person, $body, $as, 'apply-once-'.$person->public_id)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $again = $this->apply($person, $body, $as, 'apply-once-'.$person->public_id)->assertStatus(201);

        $this->assertRespondsAsDeclared($made);
        $id = (string) $made->json('id');
        $this->assertSame($id, $again->json('id'));
        $this->assertSame(1, $this->stored(InstructorApplication::class)->where('person_id', $person->id)->count());
        $made->assertJsonPath('person.id', $person->public_id)->assertJsonPath('course.id', $course->public_id)->assertJsonPath('course.name', $course->name)
            ->assertJsonPath('note', 'I have used it for years.')->assertJsonPath('status', 'open')->assertJsonPath('endedAt', null);
        $this->assertSame([['instructorApplicationId' => $id, 'personId' => $person->public_id, 'courseId' => $course->public_id]], $this->hooksOf(HookName::InstructorApplicationCreated, $id));
        $this->assertSame($course->name.' ('.$id.')', $this->app->make(RecordNames::class)->shown('instructorApplicationId', $id));
    }

    public function test_another_persons_id_is_refused_as_one_that_names_nobody(): void
    {
        $course = $this->neededCourse();
        [, $as] = $this->member();
        [$other] = $this->member();

        $theirs = $this->apply($other, ['courseId' => $course->public_id, 'note' => 'Me.'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $unknown = $this->callOperationFromRead('POST', '/api/v1/people/'.$this->unknownId()->value.'/instructorApplications', ['courseId' => $course->public_id, 'note' => 'Me.'], [...$as, 'Idempotency-Key' => 'apply-unknown-'.$this->unknownId()->value]);

        $this->assertSame($unknown->json('error'), $theirs->json('error'));
        $this->assertSame(0, $this->stored(InstructorApplication::class)->where('person_id', $other->id)->count());
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/instructorApplications', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_note_left_out_blank_or_too_long_and_a_field_not_declared_are_refused(): void
    {
        $course = $this->neededCourse();
        [$person, $as] = $this->member();

        foreach ([['courseId' => $course->public_id], ['courseId' => $course->public_id, 'note' => ''], ['courseId' => $course->public_id, 'note' => str_repeat('a', 2001)], ['courseId' => $course->public_id, 'note' => 'Me.', 'starts' => []]] as $body) {
            $this->apply($person, $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        }
        $this->assertSame(0, $this->stored(InstructorApplication::class)->where('person_id', $person->id)->count());
    }

    public function test_a_nonmember_is_refused_unless_they_teach_a_course_in_use_and_never_a_course_for_members(): void
    {
        $course = $this->neededCourse();
        $forMembers = $this->courses->forMembers();
        $taught = $this->neededCourse();
        [$nonmember, $asNonmember] = $this->signedIn();
        $teacher = $this->instructor($taught);
        $asTeacher = $this->callers->signedIn($teacher)['headers'];

        $this->apply($nonmember, ['courseId' => $course->public_id, 'note' => 'Me.'], $asNonmember)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes')
            ->assertJsonPath('error.message', 'Only members can apply to teach. A membership in good standing opens it.');
        $this->assertFalse($this->yours($course, $asNonmember)['mayApply']);
        $this->apply($teacher, ['courseId' => $forMembers->public_id, 'note' => 'Me.'], $asTeacher)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes')
            ->assertJsonPath('error.message', 'This is for members.');
        $this->assertTrue($this->yours($course, $asTeacher)['mayApply']);
        $this->apply($teacher, ['courseId' => $course->public_id, 'note' => 'Me.'], $asTeacher)->assertStatus(201);

        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$taught->public_id, headers: $this->eventsAdmin()[1])->assertStatus(200);
        $other = $this->neededCourse();
        $this->assertFalse($this->yours($other, $asTeacher)['mayApply'], 'A retired course is not one in use.');
        $this->apply($teacher, ['courseId' => $other->public_id, 'note' => 'Me.'], $asTeacher)->assertStatus(403)
            ->assertJsonPath('error.message', 'Only members can apply to teach. A membership in good standing opens it.');
    }

    public function test_a_course_not_offered_one_taught_already_and_one_applied_for_are_refused_and_yours_agrees(): void
    {
        [$person, $as] = $this->member();
        $retired = $this->neededCourse();
        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$retired->public_id, headers: $this->eventsAdmin()[1])->assertStatus(200);
        $taught = $this->neededCourse();
        $this->instructor($taught, $person);
        $applied = $this->neededCourse();
        $id = (string) $this->apply($person, ['courseId' => $applied->public_id, 'note' => 'Me.'], $as)->assertStatus(201)->json('id');
        $refusals = [
            [$this->unknownId()->value, 'unknownReference', 'Something this names could not be found.'],
            [$retired->public_id, 'unknownReference', 'Something this names could not be found.'],
            [$taught->public_id, 'alreadyInstructor', "You teach {$taught->name} already."],
            [$applied->public_id, 'alreadyApplied', "You have applied to teach {$applied->name} already. An admin will answer."],
        ];

        foreach ($refusals as [$courseId, $code, $words]) {
            $this->apply($person, ['courseId' => $courseId, 'note' => 'Me.'], $as)->assertStatus($code === 'unknownReference' ? 422 : 409)
                ->assertJsonPath('error.code', $code)->assertJsonPath('error.message', $words);
        }
        foreach ([$taught, $applied] as $course) {
            $this->assertFalse($this->yours($course, $as)['mayApply'], $course->name);
        }
        $this->assertSame($id, $this->yours($applied, $as)['instructorApplication']['id'] ?? null);
        $this->assertSame(1, $this->stored(InstructorApplication::class)->where('person_id', $person->id)->count());
    }

    public function test_yours_lets_a_member_apply_for_a_course_that_needs_more_and_their_personal_token_too(): void
    {
        $course = $this->neededCourse();
        [$person, $as] = $this->member();
        [, $token] = $this->signedInWithPersonalToken(person: $person);

        $this->assertSame([true, null], [$this->yours($course, $as)['mayApply'], $this->yours($course, $as)['instructorApplication']]);
        $this->assertTrue($this->yours($course, $token)['mayApply']);
        $this->apply($person, ['courseId' => $course->public_id, 'note' => 'Me.'], $token)->assertStatus(201);
    }

    public function test_a_member_applies_for_a_course_that_needs_no_more_instructors(): void
    {
        $full = $this->neededCourse();
        $this->instructor($full);
        $this->instructor($full);
        [$person, $as] = $this->member();

        $this->assertTrue($this->yours($full, $as)['mayApply']);
        $this->apply($person, ['courseId' => $full->public_id, 'note' => 'Me.'], $as)->assertStatus(201);
    }

    public function test_a_person_lists_their_own_and_an_admin_every_one_filtered_newest_first(): void
    {
        [$first, $person, $as, $course] = $this->opened();
        $other = $this->neededCourse();
        $second = (string) $this->apply($person, ['courseId' => $other->public_id, 'note' => 'Me too.'], $as)->assertStatus(201)->json('id');
        $this->withdraw($first, $as)->assertStatus(200);
        [, $admin] = $this->eventsAdmin();

        $own = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/instructorApplications', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertRespondsAsDeclared($own);
        $this->assertSame([$second, $first], array_column((array) $own->json('items'), 'id'));
        $this->assertSame([$second], array_column((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/instructorApplications?status=open', headers: $as)->json('items'), 'id'));
        $this->assertSame([$first], array_column((array) $this->callOperation('GET', '/api/v1/instructorApplications?courseId='.$course->public_id, headers: $admin)->assertStatus(200)->json('items'), 'id'));
        $this->assertSame([$first], array_column((array) $this->callOperation('GET', '/api/v1/instructorApplications?courseId='.$course->public_id.'&status=withdrawn', headers: $admin)->json('items'), 'id'));
        $this->assertSame([], (array) $this->callOperation('GET', '/api/v1/instructorApplications?courseId='.$this->unknownId()->value, headers: $admin)->assertStatus(200)->json('items'));
        $this->callOperation('GET', '/api/v1/instructorApplications?status=maybe', headers: $admin)->assertStatus(400);
    }

    public function test_the_person_withdraws_their_own_once_and_an_admin_declines_one_with_a_reason_the_person_is_told(): void
    {
        [$mine, , $as] = $this->opened();
        [$theirs, $other] = $this->opened();
        [, $admin] = $this->eventsAdmin();

        $this->withdraw($mine, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->withdraw($mine, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->decline($theirs, [], $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->decline($theirs, ['reason' => 'We need a year at the machine.'], $admin)->assertStatus(200)->assertJsonPath('status', 'declined');

        $this->assertCount(1, $this->hooksOf(HookName::InstructorApplicationWithdrawn, $mine));
        $this->assertCount(1, $this->hooksOf(HookName::InstructorApplicationDeclined, $theirs));
        $this->assertSame('We need a year at the machine.', $this->applicationRecord($theirs)->end_reason);
        $targets = $this->app->make(PersonOfInstructorApplication::class)->getTargets($this->notice('instructorApplication.declined'), $this->hook(HookName::InstructorApplicationDeclined, ['instructorApplicationId' => $theirs]));
        $this->assertCount(1, $targets);
        $this->assertSame($other->id, $targets[0]->recipient->person?->id);
        $this->assertSame('We need a year at the machine.', $targets[0]->parameters['reason']);
        $this->decline($theirs, ['reason' => 'Again.'], $admin)->assertStatus(409)->assertJsonPath('error.code', 'applicationEnded')
            ->assertJsonPath('error.message', "You can't decline this application. It was declined already.");
        $this->accept($mine, $admin)->assertStatus(409)->assertJsonPath('error.message', "You can't accept this application. It was withdrawn already.");
    }

    public function test_accepting_certifies_the_person_makes_the_certification_and_makes_them_active_and_a_repeat_does_it_once(): void
    {
        [$id, $person, , $course] = $this->opened();
        $this->assertNull($course->instructor_certification_id);
        [$admin, $as] = $this->eventsAdmin();

        $accepted = $this->accept($id, $as, 'accept-once-'.$id)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->accept($id, $as, 'accept-once-'.$id)->assertStatus(200)->assertJsonPath('status', 'accepted');

        $this->assertRespondsAsDeclared($accepted);
        $accepted->assertJsonPath('status', 'accepted')->assertJsonPath('person.id', $person->public_id);
        $this->assertNotNull($accepted->json('endedAt'));
        $course->refresh();
        $this->assertNotNull($course->instructor_certification_id, 'The course names a certification for its teachers now.');
        $this->assertContains($person->id, $this->activeKeys($course), 'Active for the course at once.');
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('certification_id', $course->instructor_certification_id)->where('person_id', $person->id)->count());
        $this->assertSame($admin->id, $this->applicationRecord($id)->ended_by_person_id);
        $this->assertCount(1, $this->hooksOf(HookName::InstructorApplicationAccepted, $id));
        $targets = $this->app->make(PersonOfInstructorApplication::class)->getTargets($this->notice('instructorApplication.accepted'), $this->hook(HookName::InstructorApplicationAccepted, ['instructorApplicationId' => $id]));
        $this->assertCount(1, $targets);
        $this->assertSame($person->id, $targets[0]->recipient->person?->id);
        $this->assertSame($course->name, $targets[0]->parameters['course']);
        $this->assertStringEndsWith('/portal/classes', $targets[0]->parameters['link']);
        $this->decline($id, ['reason' => 'Late.'], $as)->assertStatus(409)->assertJsonPath('error.code', 'applicationEnded');
    }

    public function test_a_person_on_the_list_already_is_accepted_and_nothing_more_is_granted(): void
    {
        [$id, $person, , $course] = $this->opened();
        $this->instructor($course, $person);
        $this->app->make(CourseInstructors::class)->change($course, $person, false);
        $holdings = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count();

        $this->accept($id, $this->eventsAdmin()[1])->assertStatus(200)->assertJsonPath('status', 'accepted');

        $this->assertSame($holdings, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->assertNotContains($person->id, $this->activeKeys($course), 'Left as they were, not active.');
    }

    public function test_an_acceptance_the_course_refuses_changes_nothing(): void
    {
        [$id, $person, , $course] = $this->opened();
        [, $as] = $this->eventsAdmin();
        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$course->public_id, headers: $as)->assertStatus(200);

        $this->accept($id, $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertNull($this->applicationRecord($id)->ended_as);
        $this->assertSame([], $this->hooksOf(HookName::InstructorApplicationAccepted, $id));
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    public function test_an_acceptance_where_the_person_does_not_meet_the_certifications_requirements_changes_nothing(): void
    {
        [$id, $person, , $course] = $this->opened();
        [, $as] = $this->eventsAdmin();
        $this->instructor($course);
        $certification = $this->stored(Certification::class)->whereKey($course->instructor_certification_id)->sole();
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['requirements' => [['type' => 'identityCheck']]], $as)->assertStatus(200);

        $this->accept($id, $as)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertNull($this->applicationRecord($id)->ended_as);
        $this->assertSame([], $this->hooksOf(HookName::InstructorApplicationAccepted, $id));
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->assertNotContains($person->id, $this->activeKeys($course));
    }

    public function test_an_application_stays_open_when_the_course_no_longer_needs_more_and_is_accepted_then(): void
    {
        [$id, $person, , $course] = $this->opened();
        $this->instructor($course);
        $this->instructor($course);
        $this->settings->set(CourseSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD, 1);

        $this->assertNull($this->applicationRecord($id)->ended_as);
        $this->assertSame($id, $this->yours($course, $this->callers->signedIn($person)['headers'])['instructorApplication']['id'] ?? null);
        $this->accept($id, $this->eventsAdmin()[1])->assertStatus(200)->assertJsonPath('status', 'accepted');
    }

    /**
     * The row keys of the people active for a course.
     *
     * @param  Course  $course  The course.
     * @return list<int>
     */
    private function activeKeys(Course $course): array
    {
        return $this->app->make(CourseInstructorList::class)->listActiveInstructors($course->id);
    }
}
