<?php

declare(strict_types=1);

namespace Tests\Feature\ClassRequests;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\HookName;
use App\Listeners\ClassRequests\ReopenClassRequestsOfCanceledClass;
use App\Listeners\ClassRequests\TellClassRequestsOfPublishedClass;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\ClassRequests\ClassRequestNotices;
use App\Services\Courses\Courses;
use App\Services\Events\EventBook;
use App\Support\Courses\CourseChange;
use App\Support\Hooks\HookListeners;
use Carbon\CarbonImmutable;

/**
 * Telling first the people who asked for a course (docs/design.md EVT-17, D150): a class of the course
 * published ends every open request for it as scheduled and tells each person once, however often the
 * hook comes; a suggestion not put under the course, a request withdrawn and a request for another course
 * are left; a private class, a draft and a general event tell nobody; a class canceled opens again the
 * requests it ended; and a merge leaves one open request for a course on the person kept. A class that is
 * over keeps the name its course had then, where a request it ended names it.
 */
final class ClassRequestPublishingTest extends ClassRequestsTestCase
{
    public function test_both_listeners_are_registered_on_the_events_parts_hooks(): void
    {
        $listeners = $this->app->make(HookListeners::class);

        $this->assertContains(TellClassRequestsOfPublishedClass::class, $listeners->of(HookName::EventPublished));
        $this->assertContains(ReopenClassRequestsOfCanceledClass::class, $listeners->of(HookName::EventCanceled));
    }

    public function test_publishing_a_class_ends_each_open_request_for_its_course_and_tells_each_person_once(): void
    {
        $course = $this->course();
        $another = $this->course();
        [$first, $asFirst] = $this->signedIn();
        [$second, $asSecond] = $this->signedIn();
        $one = (string) $this->ask($first, ['courseId' => $course->id], $asFirst)->json('id');
        $two = (string) $this->ask($second, ['courseId' => $course->id], $asSecond)->json('id');
        $elsewhere = (string) $this->ask($first, ['courseId' => $another->id], $asFirst)->json('id');
        $withdrawn = (string) $this->ask($second, ['courseId' => $another->id], $asSecond)->json('id');
        $this->callOperationFromRead('DELETE', '/api/v1/classRequests/'.$withdrawn, headers: $asSecond)->assertStatus(200);
        $class = $this->classOf($course);
        $listener = $this->app->make(TellClassRequestsOfPublishedClass::class);
        $hook = $this->eventHook(HookName::EventPublished, $class);

        $listener->handle($hook);
        $listener->handle($hook);

        foreach ([$one, $two] as $id) {
            $request = $this->request($id);
            $this->assertSame('scheduled', $request->ended_as?->value);
            $this->assertSame($class->id, $request->event_id);
            $this->assertNull($request->ended_by_person_id);
            $this->assertSame([['classRequestId' => $id, 'personId' => $id === $one ? $first->public_id : $second->public_id, 'courseId' => $course->id, 'eventId' => $class->public_id]], $this->hooksAbout(HookName::ClassRequestScheduled, $id));
        }
        $this->assertNull($this->request($elsewhere)->ended_at);
        $this->assertSame('withdrawn', $this->request($withdrawn)->ended_as?->value);
        $this->assertSame(2, $this->sendNotices());
        foreach ([$first, $second] as $person) {
            $told = $this->noticesTo(ClassRequestNotices::SCHEDULED, $person);
            $this->assertCount(1, $told, 'One notice for one request, however often the hook comes.');
            $this->assertSame($course->name, $told[0]['course']);
        }
        $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/classRequests?status=scheduled', headers: $asFirst)->assertStatus(200)
            ->assertJsonPath('items.0.id', $one)->assertJsonPath('items.0.event.id', $class->public_id)->assertJsonPath('items.0.event.title', $course->name);
    }

    public function test_a_class_that_is_over_keeps_its_courses_name_of_then_where_a_request_names_it(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['courseId' => $course->id], $as)->json('id');
        $class = $this->classOf($course);
        $this->app->make(TellClassRequestsOfPublishedClass::class)->handle($this->eventHook(HookName::EventPublished, $class));
        $this->assertSame(1, $this->sendNotices());
        $this->travelTo(CarbonImmutable::instance($this->at(7)));
        $courses = $this->app->make(Courses::class);
        $record = $courses->record($course->id);
        $this->assertInstanceOf(Course::class, $record);
        $renamed = $courses->change($record, new CourseChange('Renamed '.$course->name, null, false, null, false, null, false, null, false, null, false, null, null));
        $this->assertInstanceOf(Course::class, $renamed);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/classRequests?status=scheduled', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.id', $id)->assertJsonPath('items.0.event.title', $course->name)->assertJsonPath('items.0.course.name', 'Renamed '.$course->name);
    }

    public function test_a_private_class_a_draft_and_a_class_with_no_meeting_to_come_tell_nobody(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['courseId' => $course->id], $as)->json('id');
        $private = $this->classOf($course, publish: false, private: true);
        // The database holds that a private booking is never published, so its hook names one unpublished.
        $draft = $this->classOf($course, days: 8, publish: false);
        $listener = $this->app->make(TellClassRequestsOfPublishedClass::class);

        $listener->handle($this->eventHook(HookName::EventPublished, $private));
        $listener->handle($this->eventHook(HookName::EventPublished, $draft));

        $this->assertNull($this->request($id)->ended_at);
        $this->assertSame(0, $this->sendNotices());
        $this->assertSame([], $this->noticesTo(ClassRequestNotices::SCHEDULED, $person));
    }

    public function test_a_canceled_class_opens_again_the_requests_it_ended_once_though_the_hook_comes_twice(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['courseId' => $course->id], $as)->json('id');
        $class = $this->classOf($course);
        $this->app->make(TellClassRequestsOfPublishedClass::class)->handle($this->eventHook(HookName::EventPublished, $class));
        $this->assertSame('scheduled', $this->request($id)->ended_as?->value);
        $canceled = $this->app->make(EventBook::class)->cancel($class, 'The instructor is ill.');
        $this->assertInstanceOf(Event::class, $canceled);
        $listener = $this->app->make(ReopenClassRequestsOfCanceledClass::class);

        $listener->handle($this->eventHook(HookName::EventCanceled, $class));
        $listener->handle($this->eventHook(HookName::EventCanceled, $class));

        $request = $this->request($id);
        $this->assertNull($request->ended_at);
        $this->assertNull($request->ended_as);
        $this->assertNull($request->event_id);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/classRequests', headers: $as)->assertJsonPath('items.0.status', 'open')->assertJsonPath('items.0.event', null);
    }

    public function test_a_canceled_class_leaves_a_request_whose_person_asked_again_since(): void
    {
        $course = $this->course();
        [$person, $as] = $this->signedIn();
        $first = (string) $this->ask($person, ['courseId' => $course->id], $as)->json('id');
        $class = $this->classOf($course);
        $this->app->make(TellClassRequestsOfPublishedClass::class)->handle($this->eventHook(HookName::EventPublished, $class));
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($class, 'The room flooded.'));
        $again = (string) $this->ask($person, ['courseId' => $course->id], $as)->assertStatus(201)->json('id');

        $this->app->make(ReopenClassRequestsOfCanceledClass::class)->handle($this->eventHook(HookName::EventCanceled, $class));

        $this->assertSame('scheduled', $this->request($first)->ended_as?->value);
        $this->assertNull($this->request($again)->ended_at);
    }

    public function test_a_merge_ends_the_later_of_two_open_requests_for_one_course_then_moves_the_person(): void
    {
        $course = $this->course();
        [$kept, $as] = $this->signedIn();
        [$merged, $asMerged] = $this->signedIn();
        $first = (string) $this->ask($kept, ['courseId' => $course->id], $as)->json('id');
        $later = (string) $this->ask($merged, ['courseId' => $course->id], $asMerged)->json('id');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));

        $this->assertNull($this->request($first)->ended_at);
        $this->assertSame('withdrawn', $this->request($later)->ended_as?->value);
        $this->assertSame($kept->id, $this->request($later)->person_id);
    }
}
