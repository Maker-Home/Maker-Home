<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Jobs\Events\RecordWhatClassesRanAt;
use App\Models\Events\EventCategoryLink;
use Tests\Support\FakeActorContext;

/**
 * A class keeps a record of what it ran at (docs/design.md EVT-1, P6, P7): a class follows its course until
 * it is over or canceled, and then its course's name, text, categories, who can attend, whether the agreements of its place are asked,
 * length and seats are written once onto it, with the moment, and its pricing levels are copied onto it, and
 * all are answered from then on whatever the course becomes (EVT-43). A change of a course records its classes that are over first; a cancel
 * records in its own transaction; the scheduled job records what is over and does nothing the second time;
 * and a general event keeps no record.
 */
final class ClassRecordTest extends EventsTestCase
{
    public function test_a_class_that_is_over_keeps_what_it_ran_at_when_its_course_changes_and_a_class_to_come_follows_the_change(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(300));
        $category = $this->ground->category();
        $past = $this->events->event('Past', [$category], self::elsewhere(), $this->at(1), ['courseId' => $course->id]);
        $coming = $this->events->event('Coming', [$category], self::elsewhere(), $this->at(9), ['courseId' => $course->id]);
        $changed = $this->at(2);
        $later = $this->at(3);
        $this->travelTo($changed);
        [, $as] = $this->admin();
        [, $courses] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $this->assertNull($this->fresh($past)->recorded_at, 'Nothing is recorded until it is needed.');

        $level = $course->pricingLevels[0];
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['name' => 'Renamed course', 'pricingLevels' => [['id' => $level->id, 'memberPrice' => ['amount' => 1500, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 2000, 'currency' => $this->money(0)->currency]]], 'seats' => 4], $courses)->assertStatus(200);

        // Its pricing levels were recorded on it, as copies of its course's of its own (EVT-43).
        $read = $this->callOperation('GET', '/api/v1/events/'.$past->public_id)->assertStatus(200)
            ->assertJsonPath('title', $course->name)->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)
            ->assertJsonPath('seats.limit', 12)->assertJsonPath('categories.0.id', $category->id);
        $this->assertNotSame($level->id, $read->json('pricingLevels.0.id'), 'A copy of its own, which a change of the course reaches not.');
        $this->callOperation('GET', '/api/v1/events/'.$past->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('recordedAt', self::iso($changed))->assertJsonPath('lengthSeconds', 10800);
        $this->callOperation('GET', '/api/v1/events/'.$coming->public_id)->assertStatus(200)
            ->assertJsonPath('title', 'Renamed course')->assertJsonPath('pricingLevels.0.memberPrice.amount', 1500)->assertJsonPath('seats.limit', 4);
        $this->callOperation('GET', '/api/v1/events/'.$coming->public_id, headers: $as)->assertStatus(200)->assertJsonPath('recordedAt', null);

        $this->travelTo($later);
        [, $courses] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['seats' => 9], $courses)->assertStatus(200);
        $kept = $this->fresh($past);
        $this->assertSame([12, $changed->getTimestamp()], [$kept->seat_limit, $kept->recorded_at?->getTimestamp()], 'Recorded once, and never again.');
    }

    public function test_a_canceled_class_is_recorded_at_its_cancel(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(800), $this->money(1600), $this->money(0));
        $class = $this->events->event('Called off', [$this->ground->category()], self::elsewhere(), $this->at(4), ['courseId' => $course->id]);
        $canceled = $this->at(1, 9);
        $this->travelTo($canceled);
        [, $as] = $this->admin();

        $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/cancel', ['reason' => 'The instructor is ill.'], $as)->assertStatus(200)
            ->assertJsonPath('state', 'canceled')->assertJsonPath('recordedAt', self::iso($canceled));
        $this->ground->changeCourse($course, 'Other words.', $this->money(9900), 2);

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 800)->assertJsonPath('seats.limit', 12)->assertJsonPath('description', $course->description);
        $this->assertSame($canceled->getTimestamp(), $this->fresh($class)->recorded_at?->getTimestamp());
    }

    public function test_the_built_in_schedule_which_sets_nobody_as_acting_records_a_class_as_the_system(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(1200), $this->money(2400), $this->money(500));
        $past = $this->events->event('Over', [$this->ground->category()], self::elsewhere(), $this->at(1), ['courseId' => $course->id]);
        $this->travelTo($this->at(2));
        $nobody = new FakeActorContext;

        $this->app->call([new RecordWhatClassesRanAt, 'handle'], ['actors' => $nobody]);

        $this->assertNotNull($this->fresh($past)->recorded_at);
        $this->assertCount(1, $nobody->history, 'With nobody acting, the job acts as the system for its writes.');
        $this->assertSame([ActorOrigin::Job, ActorType::System, RecordWhatClassesRanAt::key()], [$nobody->history[0]->origin, $nobody->history[0]->type, $nobody->history[0]->cause]);
        $this->assertNull($nobody->current(), 'The job leaves nobody acting behind it.');

        $person = new FakeActorContext(FakeActorContext::person());
        $this->app->call([new RecordWhatClassesRanAt, 'handle'], ['actors' => $person]);
        $this->assertSame([], $person->history, 'Scheduled by a person, the job acts as that person.');
    }

    public function test_the_job_records_each_class_that_is_over_and_does_nothing_the_second_time_and_a_general_event_keeps_no_record(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(1200), $this->money(2400), $this->money(500));
        $category = $this->ground->category();
        $past = $this->events->event('Over', [$category], self::elsewhere(), $this->at(1), ['courseId' => $course->id]);
        $coming = $this->events->event('Coming', [$category], self::elsewhere(), $this->at(9), ['courseId' => $course->id]);
        $general = $this->events->event('A general event', [$category], self::elsewhere(), $this->at(1), ['seats' => 7, 'prices.member' => $this->money(300), 'prices.nonmember' => $this->money(600)]);
        $generalBefore = $this->fresh($general)->getAttributes();
        $ran = $this->at(2);
        $later = $this->at(3);
        $this->travelTo($ran);

        [$first] = $this->runCommand('mh:scheduling:run-job', ['job' => RecordWhatClassesRanAt::key()]);
        $this->assertSame(0, $first);
        $recorded = $this->fresh($past);
        $this->assertSame([$course->name, 12, 10800, $ran->getTimestamp()], [$recorded->title, $recorded->seat_limit, $recorded->length_seconds, $recorded->recorded_at?->getTimestamp()]);
        $this->assertNull($this->fresh($coming)->recorded_at);
        $this->assertSame($generalBefore, $this->fresh($general)->getAttributes(), 'A general event states its own and keeps no record.');
        $links = $this->stored(EventCategoryLink::class)->where('event_id', $past->id)->count();
        $this->assertSame(1, $links);

        $this->travelTo($later);
        $this->ground->changeCourse($course, 'Other words.', $this->money(100), 3);
        [$second] = $this->runCommand('mh:scheduling:run-job', ['job' => RecordWhatClassesRanAt::key()]);
        $this->assertSame(0, $second);
        $again = $this->fresh($past);
        $this->assertSame([12, $ran->getTimestamp()], [$again->seat_limit, $again->recorded_at?->getTimestamp()]);
        $this->assertSame($links, $this->stored(EventCategoryLink::class)->where('event_id', $past->id)->count());
    }
}
