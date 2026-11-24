<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use Illuminate\Support\Facades\DB;

/**
 * A class is not published without an instructor (docs/design.md EVT-18, EVT-11, EVT-15): publishing a
 * class nobody teaches is refused with what it lacks, under the key its instructors go by, and once
 * somebody teaches it, it is published; a general event needs nobody; the repeats of a published class
 * are taught by those who teach it and are published, and a published class whose instructor was taken
 * off since repeats nothing.
 */
final class ClassNeedsInstructorTest extends EventsTestCase
{
    public function test_a_class_nobody_teaches_is_refused_publishing_until_somebody_teaches_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $class = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['courseId' => $course->id], publish: false);
        $path = '/api/v1/events/'.$class->public_id;

        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'eventIncomplete')
            ->assertJsonPath('error.fields', ['instructors' => 'It needs an instructor.']);
        $this->assertNull($this->fresh($class)->published_at);

        $teacher = $this->people->person();
        $this->onCourseList($class, [$teacher]);
        $this->callOperationFromRead('PUT', $path.'/instructors', ['personIds' => [$teacher->public_id]], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(200)->assertJsonPath('state', 'published');
    }

    public function test_a_general_event_is_published_with_nobody_teaching_it(): void
    {
        [, $as] = $this->admin();
        $event = $this->events->event('A meetup', [$this->ground->category()], self::elsewhere(), $this->at(5), ['registration' => EventRegistration::None], publish: false);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/publish', null, $as)->assertStatus(200)->assertJsonPath('state', 'published');
        $this->assertFalse($this->stored(EventInstructor::class)->where('event_id', $event->id)->exists());
    }

    public function test_the_repeats_of_a_published_class_are_taught_by_its_instructors_and_one_nobody_teaches_repeats_nothing(): void
    {
        [, $as] = $this->admin();
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $teacher = $this->people->person();
        $class = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['courseId' => $course->id], instructors: [$teacher]);
        $path = '/api/v1/events/'.$class->public_id.'/repeat';

        $repeats = (array) $this->callOperationFromRead('POST', $path, ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(201)->json('items');
        $this->assertCount(2, $repeats);
        foreach ($repeats as $repeat) {
            $this->assertSame('published', $repeat['state']);
            $made = $this->stored(Event::class)->where('public_id', $repeat['id'])->firstOrFail();
            $this->assertSame([$teacher->id], $this->stored(EventInstructor::class)->where('event_id', $made->id)->pluck('person_id')->all());
        }

        // The run is extended from its last event, whose instructor is taken off.
        $last = $this->stored(Event::class)->where('public_id', $repeats[1]['id'])->firstOrFail();
        $this->events->withoutInstructors($last);
        $before = DB::table('events')->count();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$last->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'eventIncomplete')
            ->assertJsonPath('error.message', 'You can\'t repeat this class until it has an instructor.')
            ->assertJsonPath('error.fields', ['instructors' => 'It needs an instructor.']);
        $this->assertSame($before, DB::table('events')->count());
    }
}
