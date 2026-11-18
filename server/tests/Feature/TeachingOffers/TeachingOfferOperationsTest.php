<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\TeachingOffers\TeachingOfferEnd;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\ClassScheduling;
use App\Services\Events\EventInstructors;
use App\Services\People\PersonMergeService;
use App\Services\TeachingOffers\InstructorOfTeachingOffer;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Api\Caller;
use App\Support\Notifications\RecordNames;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;

/**
 * The operations of offers to teach (docs/design.md EVT-18, P12, SEC-10, SEC-17): one of a course's
 * instructors offers to teach the course while it needs a teacher, or a class of it that is coming with no
 * instructor; a person who is no instructor, an instructor of another course, a personal token and a key
 * are refused, and so is an offer for what needs no teacher, a second offer and one after the need ended.
 * The instructor lists their own and an admin every one; the instructor withdraws theirs and an admin
 * declines one with a reason. Another person's id, and another person's offer, are answered as one that
 * names nothing. Nothing an offer answers names a person who asked for the course.
 */
final class TeachingOfferOperationsTest extends TeachingOffersTestCase
{
    public function test_an_instructor_offers_for_a_course_that_needs_a_teacher_and_a_repeat_with_the_same_key_makes_no_second(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $body = ['courseId' => $course->public_id, 'starts' => $this->starts(), 'note' => 'Evenings suit me.'];

        $made = $this->offer($teacher, $body, $as, 'offer-once-'.$teacher->public_id)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $again = $this->offer($teacher, $body, $as, 'offer-once-'.$teacher->public_id)->assertStatus(201);

        $this->assertAnswersAsDeclared($made);
        $id = (string) $made->json('id');
        $this->assertSame($id, $again->json('id'));
        $this->assertSame(1, $this->stored(TeachingOffer::class)->where('person_id', $teacher->id)->count());
        $made->assertJsonPath('person.id', $teacher->public_id)->assertJsonPath('course.id', $course->public_id)->assertJsonPath('event', null)
            ->assertJsonPath('note', 'Evenings suit me.')->assertJsonPath('status', 'open')->assertJsonPath('endedAt', null)->assertJsonCount(2, 'starts');
        $hooks = $this->hooksWith(HookName::TeachingOfferCreated, 'teachingOfferId', $id);
        $this->assertCount(1, $hooks);
        $this->assertEquals(['teachingOfferId' => $id, 'personId' => $teacher->public_id, 'courseId' => $course->public_id], array_filter($hooks[0], static fn (mixed $value): bool => $value !== null));
        $this->assertSame(1, $this->demandOf($course)['openOfferCount']);
    }

    public function test_another_persons_id_is_answered_as_one_that_names_nobody(): void
    {
        $course = $this->neededCourse();
        [, $as] = $this->teacherOf($course);
        [$other] = $this->teacherOf($course);

        $theirs = $this->offer($other, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as);
        $unknown = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/teachingOffers', ['courseId' => $course->public_id, 'starts' => $this->starts()], [...$as, 'Idempotency-Key' => 'offer-unknown']);

        $theirs->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->json('error'), $theirs->json('error'));
        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('person_id', $other->id)->count());
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/teachingOffers', headers: $as)->assertStatus(404);
    }

    public function test_a_field_not_declared_both_a_course_and_a_class_a_course_without_starts_and_a_start_past_are_refused(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $class = $this->classIn($course, 48);

        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts(), 'extra' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->offer($teacher, ['courseId' => $course->public_id, 'eventId' => $class->public_id], $as)->assertStatus(400)->assertJsonPath('error.fields.eventId', 'Offer to teach a course or a class, not both.');
        $this->offer($teacher, ['courseId' => $course->public_id], $as)->assertStatus(400)->assertJsonPath('error.fields.starts', 'Give the dates you can teach.');
        $this->offer($teacher, ['note' => 'Any time.'], $as)->assertStatus(400)->assertJsonPath('error.fields.courseId', 'Choose a course, or a class.');
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => ['2001-01-01T18:00:00Z']], $as)->assertStatus(400)->assertJsonPath('error.fields', ['starts.0' => 'The start time must be in the future.']);

        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('person_id', $teacher->id)->count());
    }

    public function test_a_person_who_is_no_instructor_and_an_instructor_of_another_course_are_refused(): void
    {
        $course = $this->neededCourse();
        [$stranger, $asStranger] = $this->signedIn();
        [$otherTeacher, $asOther] = $this->teacherOf($this->demandCourse());

        $this->offer($stranger, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asStranger)->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor');
        $this->offer($otherTeacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor')
            ->assertJsonPath('error.message', "You can't offer to teach {$course->name}. Only its instructors can.");
        $this->offer($otherTeacher, ['eventId' => $this->classIn($course, 48)->public_id], $asOther)->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor');

        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('course_id', $course->id)->count());
    }

    public function test_an_offer_for_what_needs_no_teacher_a_second_offer_and_one_after_the_need_ended_are_refused(): void
    {
        $quiet = $this->demandCourse();
        [$quietTeacher, $asQuiet] = $this->teacherOf($quiet);
        $this->asked($quiet);
        $this->offer($quietTeacher, ['courseId' => $quiet->public_id, 'starts' => $this->starts()], $asQuiet)->assertStatus(409)->assertJsonPath('error.code', 'teacherNotNeeded');

        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        [$late, $asLate] = $this->teacherOf($course);
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201);
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyOffered');

        $class = $this->classIn($course, 72);
        $this->offer($late, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asLate)->assertStatus(409)->assertJsonPath('error.code', 'teacherNotNeeded');
        $this->offer($late, ['eventId' => $class->public_id], $asLate)->assertStatus(201)->assertJsonPath('event.id', $class->public_id)->assertJsonPath('starts', []);
        $this->offer($late, ['eventId' => $class->public_id], $asLate)->assertStatus(409)->assertJsonPath('error.code', 'alreadyOffered');

        $this->app->make(EventInstructors::class)->set($class, [$teacher]);
        $this->offer($teacher, ['eventId' => $class->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'teacherNotNeeded');
    }

    public function test_a_personal_token_and_a_key_are_refused(): void
    {
        $course = $this->neededCourse();
        [$teacher] = $this->teacherOf($course);
        [, $asToken] = $this->signedIn(scope: TokenScope::PersonalToken, person: $teacher);

        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asToken)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/teachingOffers', headers: $asToken)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forRecord($key, Permission::EventsTeachingOfferOffer, $teacher));
        $this->assertTrue(Permission::EventsTeachingOfferOffer->personOnly(), 'No key may hold it.');
    }

    public function test_an_instructor_lists_their_own_and_an_admin_every_one_filtered_newest_first(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        [$other, $asOther] = $this->teacherOf($course);
        $class = $this->classIn($this->neededCourse(), 48);
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $this->stored(Course::class)->whereKey((int) $class->course_id)->sole(), $teacher));
        $first = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        $second = (string) $this->offer($teacher, ['eventId' => $class->public_id], $as)->assertStatus(201)->json('id');
        $theirs = (string) $this->offer($other, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();

        $own = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/teachingOffers', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([$second, $first], array_column((array) $own->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/teachingOffers', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $every = $this->callOperation('GET', '/api/v1/teachingOffers?courseId='.$course->public_id.'&status=open', headers: $asAdmin)->assertStatus(200);
        $this->assertSame([$theirs, $first], array_column((array) $every->json('items'), 'id'));
        $byClass = $this->callOperation('GET', '/api/v1/teachingOffers?eventId='.$class->public_id, headers: $asAdmin)->assertStatus(200);
        $this->assertSame([$second], array_column((array) $byClass->json('items'), 'id'));
        $this->assertSame([], $this->callOperation('GET', '/api/v1/teachingOffers?courseId='.$this->unknownId()->value, headers: $asAdmin)->assertStatus(200)->json('items'));
        $this->callOperation('GET', '/api/v1/teachingOffers?state=open', headers: $asAdmin)->assertStatus(400);
    }

    public function test_an_instructor_withdraws_their_own_and_an_admin_declines_one_with_a_reason_the_instructor_is_told(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        [$other, $asOther] = $this->teacherOf($course);
        $mine = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        $theirs = (string) $this->offer($other, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();

        $this->callOperation('DELETE', '/api/v1/teachingOffers/'.$mine.'?reason=No', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->withdraw($theirs, $as)->assertStatus(404);
        $this->withdraw($mine, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->decline($theirs, [], $asAdmin)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->decline($theirs, ['reason' => 'Another instructor is teaching it.'], $asAdmin)->assertStatus(200)->assertJsonPath('status', 'declined');

        $this->assertCount(1, $this->hooksWith(HookName::TeachingOfferWithdrawn, 'teachingOfferId', $mine));
        $this->assertCount(1, $this->hooksWith(HookName::TeachingOfferDeclined, 'teachingOfferId', $theirs));
        $targets = $this->app->make(InstructorOfTeachingOffer::class)->targets($this->notice('teachingOffer.declined'), $this->hook(HookName::TeachingOfferDeclined, ['teachingOfferId' => $theirs]));
        $this->assertCount(1, $targets);
        $this->assertSame($other->id, $targets[0]->recipient->person?->id);
        $this->assertSame('Another instructor is teaching it.', $targets[0]->parameters['reason']);
        $this->assertSame(0, $this->demandOf($course)['openOfferCount']);
        $this->accept($theirs, ['startsAt' => $this->starts()[0]], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'offerEnded');
    }

    public function test_the_events_role_is_told_of_an_offer_and_its_record_is_named_by_its_course(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');

        $entry = $this->notice('teachingOffer.created');
        $this->assertSame(HookName::TeachingOfferCreated, $entry->hook);
        $this->assertSame($course->name.' ('.$id.')', $this->app->make(RecordNames::class)->shown('teachingOfferId', $id));
        $offered = $this->hooksWith(HookName::TeachingOfferCreated, 'teachingOfferId', $id)[0];
        $this->assertSame([], array_diff(array_keys($offered), ['teachingOfferId', 'personId', 'courseId', 'eventId']), 'It names the instructor, and nobody who asked.');
    }

    public function test_a_teacher_sees_the_count_of_open_offers_on_their_own_course_and_nobody_who_offered(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $class = $this->classIn($course, 48);
        $this->offer($teacher, ['eventId' => $class->public_id], $as)->assertStatus(201);

        $this->assertSame(0, $this->demandOf($course, $as)['openOfferCount'], 'An offer for a class is not one for the course.');
        $other = $this->neededCourse();
        [$otherTeacher, $asOther] = $this->teacherOf($other);
        $this->offer($otherTeacher, ['courseId' => $other->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(201);
        $this->assertSame(1, $this->demandOf($other, $asOther)['openOfferCount']);
        $this->assertArrayNotHasKey('demand', (array) $this->callOperation('GET', '/api/v1/courses/'.$other->public_id, headers: $as)->assertStatus(200)->json(), 'Another course\'s teacher reads no demand of it.');
    }

    public function test_each_start_is_one_moment_once_at_most_a_year_ahead_and_six_starts_are_refused(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $start = CarbonImmutable::now()->addDays(14)->setTime(18, 0)->utc();
        $sameMoment = [$start->format('Y-m-d\TH:i:s\Z'), $start->setTimezone('+02:00')->format('Y-m-d\TH:i:sP')];
        $six = array_map(static fn (int $week): string => $start->addWeeks($week)->format('Y-m-d\TH:i:s\Z'), range(0, TeachingOffers::MOST_STARTS));

        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $sameMoment], $as)->assertStatus(400)->assertJsonPath('error.fields', ['starts.1' => 'You gave this date already.']);
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => [$start->addDays(ClassScheduling::MOST_DAYS_AHEAD)->format('Y-m-d\TH:i:s\Z')]], $as)->assertStatus(400)->assertJsonPath('error.fields', ['starts.0' => 'You can offer a date at most a year ahead.']);
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $six], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $withinOneSecond = [$start->format('Y-m-d\TH:i:s').'.100Z', $start->format('Y-m-d\TH:i:s').'.200Z'];
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $withinOneSecond], $as)->assertStatus(400)->assertJsonPath('error.fields', ['starts.1' => 'You gave this date already.']);

        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('person_id', $teacher->id)->count());
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => array_slice($six, 0, TeachingOffers::MOST_STARTS)], $as)->assertStatus(201)->assertJsonCount(TeachingOffers::MOST_STARTS, 'starts');
    }

    public function test_a_draft_or_a_private_class_is_answered_to_every_caller_as_one_that_is_not_there(): void
    {
        $course = $this->demandCourse();
        [$teacher, $as] = $this->teacherOf($course);
        [$stranger, $asStranger] = $this->signedIn();
        $start = CarbonImmutable::now()->addDays(3)->startOfMinute()->toDateTimeImmutable();
        $draft = $this->events->event('Class', [$this->category], EventFixture::area($this->ground->area('Area '.$this->unknownId()->value)), $start, ['courseId' => $course->public_id], minutes: 60, publish: false);
        $private = $this->events->event('Class', [$this->category], EventFixture::area($this->ground->area('Area '.$this->unknownId()->value)), $start, ['courseId' => $course->public_id, 'private' => true], minutes: 60, publish: false);
        $nothing = $this->offer($stranger, ['eventId' => $this->unknownId()->value], $asStranger)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->json('error');

        foreach ([$draft, $private] as $class) {
            $this->assertSame($nothing, $this->offer($stranger, ['eventId' => $class->public_id], $asStranger)->json('error'));
            $this->assertSame($nothing, $this->offer($teacher, ['eventId' => $class->public_id], $as)->json('error'));
        }
        $this->assertSame(0, $this->stored(TeachingOffer::class)->whereIn('person_id', [$teacher->id, $stranger->id])->count());
    }

    public function test_withdrawing_an_offer_that_ended_answers_it_as_it_stands_declining_it_is_refused_and_nothing_is_announced(): void
    {
        $course = $this->demandCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $class = $this->classIn($course, 48);
        $id = (string) $this->offer($teacher, ['eventId' => $class->public_id], $as)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();
        $this->accept($id, [], $asAdmin)->assertStatus(200);

        $this->withdraw($id, $as)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->decline($id, ['reason' => 'Not this term.'], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'offerEnded')
            ->assertJsonPath('error.message', "You can't decline this offer. It was accepted already.");

        $this->assertSame([], $this->hooksWith(HookName::TeachingOfferWithdrawn, 'teachingOfferId', $id));
        $this->assertSame([], $this->hooksWith(HookName::TeachingOfferDeclined, 'teachingOfferId', $id));
        $this->assertSame([$teacher->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(EventInstructors::class)->of([$class])[$class->id]));
    }

    public function test_a_person_taken_off_the_course_s_list_cannot_offer_and_an_admin_cannot_offer_for_another(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        [, $asAdmin] = $this->eventsAdmin();
        [, $asGlobal] = $this->signedIn(Permission::cases());

        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asAdmin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asGlobal)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->revokeInstructor($course->id, $teacher->id);
        $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor');

        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('person_id', $teacher->id)->count());
    }

    public function test_a_merge_of_two_people_who_each_hold_an_open_offer_for_one_course_leaves_one_open(): void
    {
        $course = $this->neededCourse();
        [$kept, $asKept] = $this->teacherOf($course);
        [$merged, $asMerged] = $this->teacherOf($course);
        $first = (string) $this->offer($kept, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asKept)->assertStatus(201)->json('id');
        $later = (string) $this->offer($merged, ['courseId' => $course->public_id, 'starts' => $this->starts()], $asMerged)->assertStatus(201)->json('id');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMergeService::class)->merge($kept, $merged, $kept));

        $this->assertNull($this->offerRecord($first)->ended_as);
        $this->assertSame(TeachingOfferEnd::Withdrawn, $this->offerRecord($later)->ended_as, 'The later of the two ends as withdrawn.');
        $this->assertSame([$kept->id], array_values(array_unique(array_map(intval(...), $this->stored(TeachingOffer::class)->whereIn('public_id', [$first, $later])->pluck('person_id')->all()))));
        $this->assertSame(1, $this->demandOf($course)['openOfferCount']);
    }
}
