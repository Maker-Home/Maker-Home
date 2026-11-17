<?php

declare(strict_types=1);

namespace Tests\Feature\ClassRequests;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\ClassRequests\ClassRequestsFrom;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Courses\Course;
use App\Models\Memberships\Membership;
use App\Services\ClassRequests\ClassRequestNotices;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Courses\Courses;
use App\Support\ClassRequests\ClassRequestSettings;
use Carbon\CarbonImmutable;

/**
 * The operations of class requests (docs/design.md EVT-17, P12, SEC-10, SEC-17): asking for a course or
 * suggesting a class, refused while a class is coming, for a course asked for already, for a course for
 * members by a nonmember, and past the open suggestions one person may have; listing one's own and every
 * one; changing the days and times, and an admin putting a suggestion under a course; withdrawing one's
 * own, and an admin closing one with a reason the person is told. Another person's id, and another
 * person's request, are answered as one that names nothing.
 */
final class ClassRequestOperationsTest extends ClassRequestsTestCase
{
    public function test_a_person_asks_for_a_course_and_a_repeat_with_the_same_key_makes_no_second_request(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        $body = ['courseId' => $course->id, 'weekdays' => ['saturday', 'tuesday'], 'timesOfDay' => ['evening']];

        $made = $this->ask($person, $body, $as, 'ask-once-'.$person->public_id)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $again = $this->ask($person, $body, $as, 'ask-once-'.$person->public_id)->assertStatus(201);

        $this->assertAnswersAsDeclared($made);
        $id = (string) $made->json('id');
        $this->assertSame($id, $again->json('id'));
        $this->assertSame(1, $this->stored(ClassRequest::class)->where('person_id', $person->id)->count());
        $made->assertJsonPath('person.id', $person->public_id)->assertJsonPath('course.id', $course->id)->assertJsonPath('course.name', $course->name)
            ->assertJsonPath('suggestion', null)->assertJsonPath('weekdays', ['tuesday', 'saturday'])->assertJsonPath('timesOfDay', ['evening'])
            ->assertJsonPath('status', 'open')->assertJsonPath('event', null)->assertJsonPath('endedAt', null);
        $this->assertSame([['classRequestId' => $id, 'personId' => $person->public_id, 'courseId' => $course->id, 'suggestion' => false]], $this->hooksAbout(HookName::ClassRequestCreated, $id));
    }

    public function test_another_persons_id_is_answered_as_one_that_names_nobody(): void
    {
        $course = $this->course();
        [, $as] = $this->signedIn();
        [$other] = $this->signedIn();
        $unknown = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/classRequests', ['courseId' => $course->id], [...$as, 'Idempotency-Key' => 'ask-unknown']);

        $theirs = $this->ask($other, ['courseId' => $course->id], $as);

        $theirs->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $unknown->assertStatus(404);
        $this->assertSame($unknown->json('error'), $theirs->json('error'));
        $this->assertSame(0, $this->stored(ClassRequest::class)->where('person_id', $other->id)->count());
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/classRequests', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_field_not_declared_both_a_course_and_a_suggestion_neither_and_a_day_given_twice_are_refused(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        $suggestion = ['name' => 'Intro to soldering', 'description' => 'Through-hole parts.'];

        $this->ask($person, ['courseId' => $course->id, 'extra' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->ask($person, ['courseId' => $course->id, 'suggestion' => $suggestion], $as)->assertStatus(400)->assertJsonPath('error.fields.courseId', 'Ask for a course or suggest a class, not both.');
        $this->ask($person, ['weekdays' => ['monday']], $as)->assertStatus(400)->assertJsonPath('error.fields.suggestion', 'Choose a course, or suggest a class.');
        $this->ask($person, ['courseId' => $course->id, 'weekdays' => ['monday', 'monday']], $as)->assertStatus(400);
        $this->ask($person, ['courseId' => $course->id, 'weekdays' => ['someday']], $as)->assertStatus(400);
        $this->ask($person, ['suggestion' => ['name' => '', 'description' => 'Nothing.']], $as)->assertStatus(400);

        $this->assertSame(0, $this->stored(ClassRequest::class)->where('person_id', $person->id)->count());
    }

    public function test_asking_is_refused_while_a_class_is_coming_for_a_course_asked_for_already_and_for_one_not_offered(): void
    {
        $scheduled = $this->course();
        $this->classOf($scheduled);
        $course = $this->course();
        $retired = $this->course();
        $courses = $this->app->make(Courses::class);
        $courses->retire($courses->record($retired->id) ?? throw new \LogicException('The course is on record.'));
        [$person, $as] = $this->signedIn();

        $this->ask($person, ['courseId' => $scheduled->id], $as)->assertStatus(409)->assertJsonPath('error.code', 'classScheduled')
            ->assertJsonPath('error.message', 'A class of this course is scheduled. Register for it, or join its waitlist.');
        $this->ask($person, ['courseId' => $course->id], $as)->assertStatus(201);
        $this->ask($person, ['courseId' => $course->id], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyRequested');
        $this->ask($person, ['courseId' => $retired->id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->ask($person, ['courseId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_draft_class_or_one_that_has_started_does_not_stop_the_asking(): void
    {
        $course = $this->course();
        $this->classOf($course, publish: false);
        $this->classOf($course, start: CarbonImmutable::now()->subMinutes(30)->toDateTimeImmutable());
        [$person, $as] = $this->signedIn();

        $this->ask($person, ['courseId' => $course->id], $as)->assertStatus(201);
    }

    public function test_a_nonmember_is_refused_a_course_for_members_and_any_course_where_only_members_may_ask(): void
    {
        $forMembers = $this->ground->membersCourse($this->money(0));
        $course = $this->course();
        [$nonmember, $asNonmember] = $this->signedIn();
        [$member, $asMember] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        $this->ask($nonmember, ['courseId' => $forMembers->id], $asNonmember)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->ask($member, ['courseId' => $forMembers->id], $asMember)->assertStatus(201);
        $this->settings->set(ClassRequestSettings::CLASS_REQUESTS_FROM, ClassRequestsFrom::Members->value);
        $this->ask($nonmember, ['courseId' => $course->id], $asNonmember)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes')
            ->assertJsonPath('error.message', 'Only members can ask for a class. A membership in good standing opens it.');
        $this->ask($member, ['courseId' => $course->id], $asMember)->assertStatus(201);
    }

    public function test_a_suggestion_is_announced_as_one_and_a_person_has_five_open_at_most(): void
    {
        [$person, $as] = $this->signedIn();
        $ids = [];
        for ($made = 0; $made < ClassRequests::MOST_OPEN_SUGGESTIONS; $made++) {
            $ids[] = (string) $this->ask($person, ['suggestion' => ['name' => "Class {$made}", 'description' => 'What it teaches.']], $as)->assertStatus(201)->assertJsonPath('course', null)
                ->assertJsonPath('suggestion.name', "Class {$made}")->json('id');
        }

        $this->ask($person, ['suggestion' => ['name' => 'One more', 'description' => 'What it teaches.']], $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->callOperation('DELETE', '/api/v1/classRequests/'.$ids[0], headers: $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->ask($person, ['suggestion' => ['name' => 'One more', 'description' => 'What it teaches.']], $as)->assertStatus(201);
        $this->assertTrue($this->hooksAbout(HookName::ClassRequestCreated, $ids[1])[0]['suggestion']);
    }

    public function test_the_events_role_is_told_of_a_suggestion_and_of_no_ask_for_a_course(): void
    {
        $entry = null;
        foreach (ClassRequestNotices::entries() as $declared) {
            if ($declared->key === ClassRequestNotices::SUGGESTED) {
                $entry = $declared;
            }
        }

        $this->assertNotNull($entry);
        $this->assertSame(HookName::ClassRequestCreated, $entry->hook);
        $this->assertSame(['suggestion' => true], $entry->onlyWhen);
        $this->assertSame(['events'], $entry->startingRoleKeys);
        $this->assertSame('classRequestId', $entry->namesRecord);
    }

    public function test_a_person_lists_their_own_and_an_admin_lists_every_one_filtered_newest_first(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        [$other, $asOther] = $this->signedIn();
        [, $asAdmin] = $this->eventsAdmin();
        $mine = (string) $this->ask($person, ['courseId' => $course->id], $as)->json('id');
        $suggested = (string) $this->ask($person, ['suggestion' => ['name' => 'Resin casting', 'description' => 'Molds and resin.']], $as)->json('id');
        $theirs = (string) $this->ask($other, ['courseId' => $course->id], $asOther)->json('id');

        $own = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/classRequests', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertAnswersAsDeclared($own);
        $this->assertSame([$suggested, $mine], array_column((array) $own->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/classRequests?suggestion=true', headers: $as)->assertJsonPath('items.0.id', $suggested)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/classRequests', headers: $as)->assertStatus(403)->assertJsonPath('error.permission', 'events.classRequest.view');
        $every = $this->callOperation('GET', '/api/v1/classRequests?courseId='.$course->id, headers: $asAdmin)->assertStatus(200);
        $this->assertSame([$theirs, $mine], array_column((array) $every->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/classRequests?courseId='.$this->unknownId()->value, headers: $asAdmin)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', '/api/v1/classRequests?status=open&suggestion=false&courseId='.$course->id.'&limit=1', headers: $asAdmin)->assertJsonPath('items.0.id', $theirs)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/classRequests?status=someday', headers: $asAdmin)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/classRequests?state=open', headers: $asAdmin)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/classRequests', headers: $asAdmin)->assertStatus(200)->assertJsonPath('items.0.id', $theirs);
    }

    public function test_a_token_of_another_scope_is_refused(): void
    {
        [$person, $as] = $this->signedIn(scope: TokenScope::PersonalToken);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/classRequests', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_a_person_changes_their_days_and_only_an_admin_puts_a_suggestion_under_a_course(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        [, $asOther] = $this->signedIn();
        [, $asAdmin] = $this->eventsAdmin();
        $asked = (string) $this->ask($person, ['courseId' => $course->id, 'weekdays' => ['monday']], $as)->json('id');
        $suggested = (string) $this->ask($person, ['suggestion' => ['name' => 'Resin casting', 'description' => 'Molds and resin.']], $as)->json('id');

        $changed = $this->callOperation('PATCH', '/api/v1/classRequests/'.$asked, ['weekdays' => ['sunday', 'friday'], 'timesOfDay' => []], $as)->assertStatus(200);
        $this->assertAnswersAsDeclared($changed);
        $changed->assertJsonPath('weekdays', ['friday', 'sunday'])->assertJsonPath('timesOfDay', []);
        $this->callOperation('PATCH', '/api/v1/classRequests/'.$asked, ['weekdays' => ['monday']], $asOther)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PATCH', '/api/v1/classRequests/'.$this->unknownId()->value, ['weekdays' => ['monday']], $as)->assertStatus(404);
        $this->callOperation('PATCH', '/api/v1/classRequests/'.$suggested, ['courseId' => $course->id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/classRequests/'.$asked, ['courseId' => $course->id], $asAdmin)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', '/api/v1/classRequests/'.$suggested, ['courseId' => $course->id], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'alreadyRequested');
        $other = $this->course();
        $this->callOperation('PATCH', '/api/v1/classRequests/'.$suggested, ['courseId' => $other->id], $asAdmin)->assertStatus(200)
            ->assertJsonPath('course.id', $other->id)->assertJsonPath('suggestion.name', 'Resin casting');
        $this->assertSame('Molds and resin.', $this->request($suggested)->suggested_description);
        $this->callOperation('PATCH', '/api/v1/classRequests/'.$asked, ['note' => 'x'], $as)->assertStatus(400);
    }

    public function test_a_person_withdraws_their_own_and_an_admin_closes_one_with_a_reason_the_person_is_told(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        [$admin, $asAdmin] = $this->eventsAdmin();
        $mine = (string) $this->ask($person, ['courseId' => $course->id], $as)->json('id');
        $suggested = (string) $this->ask($person, ['suggestion' => ['name' => 'Resin casting', 'description' => 'Molds and resin.']], $as)->json('id');

        $this->callOperation('DELETE', '/api/v1/classRequests/'.$mine.'?reason=Mine', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $withdrawn = $this->callOperation('DELETE', '/api/v1/classRequests/'.$mine, headers: $as)->assertStatus(200);
        $this->assertAnswersAsDeclared($withdrawn);
        $withdrawn->assertJsonPath('status', 'withdrawn');
        $this->callOperation('DELETE', '/api/v1/classRequests/'.$mine, headers: $as)->assertStatus(200)->assertJsonPath('endedAt', $withdrawn->json('endedAt'));
        $this->callOperation('DELETE', '/api/v1/classRequests/'.$suggested, headers: $asAdmin)->assertStatus(400)->assertJsonPath('error.fields.reason', 'Say why the request is closed. The person who asked is told.');
        $this->callOperation('DELETE', '/api/v1/classRequests/'.$suggested.'?reason='.rawurlencode('We have no room for resin.'), headers: $asAdmin)->assertStatus(200)->assertJsonPath('status', 'closed');
        $this->callOperation('DELETE', '/api/v1/classRequests/'.$suggested.'?reason=Again', headers: $asAdmin)->assertStatus(200)->assertJsonPath('status', 'closed');

        $this->assertSame(1, $this->sendNotices());
        $this->assertSame([['course' => 'Resin casting', 'reason' => 'We have no room for resin.']], $this->noticesTo(ClassRequestNotices::CLOSED, $person));
        $this->assertCount(1, $this->hooksAbout(HookName::ClassRequestClosed, $suggested));
        $this->assertSame([], $this->hooksAbout(HookName::ClassRequestClosed, $mine));
        $stored = $this->request($suggested);
        $this->assertSame($admin->id, $stored->ended_by_person_id);
        $this->assertSame('We have no room for resin.', $stored->end_reason);
        $this->assertSame($person->id, $this->request($mine)->ended_by_person_id);
    }

    public function test_a_caller_without_the_permission_is_refused_listing_every_request(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPersonView]);

        $this->callOperation('GET', '/api/v1/classRequests', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_course_retired_after_it_was_asked_for_is_still_named(): void
    {
        $facts = $this->course();
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['courseId' => $facts->id], $as)->json('id');
        $course = $this->stored(Course::class)->where('public_id', $facts->id)->sole();
        $this->assertInstanceOf(Course::class, $course);
        $this->app->make(Courses::class)->retire($course);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/classRequests', headers: $as)->assertJsonPath('items.0.id', $id)->assertJsonPath('items.0.course.name', $facts->name);
    }
}
