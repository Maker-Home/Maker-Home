<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\Events\CourseRepository;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\ClassRecords;
use App\Support\Events\CourseDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A class is recorded only when it is still over once its lock is held (docs/design.md EVT-1): the
 * scheduled job finds a class over, and a meeting to come may be added before the job holds the class. The
 * record reads the meetings again, finds the class not over, and leaves it unrecorded, so it goes on
 * following its course.
 */
final class ClassRecordedOnlyWhenOverTest extends EventsTestCase
{
    public function test_a_class_given_a_meeting_to_come_after_it_was_found_over_is_not_recorded(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $class = $this->events->event('Given another meeting', [$this->ground->category()], self::elsewhere(), $this->at(-3), ['courseId' => $course->id], publish: false);
        $found = $this->stored(Event::class)->whereKey($class->id)->sole();
        $later = CarbonImmutable::instance($this->at(5));
        DB::transaction(static fn (): bool => (new EventMeeting(['event_id' => $class->id, 'starts_at' => $later, 'ends_at' => $later->addHours(2)]))->save());

        $recorded = DB::transaction(fn (): bool => $this->app->make(ClassRecords::class)->record($found, $this->getDetails($found)));

        $this->assertFalse($recorded);
        $this->assertNull($this->fresh($class)->recorded_at, 'A class with a meeting to come is not recorded.');
    }

    public function test_a_class_that_is_still_over_is_recorded(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $class = $this->events->event('Over', [$this->ground->category()], self::elsewhere(), $this->at(-3), ['courseId' => $course->id], publish: false);
        $found = $this->stored(Event::class)->whereKey($class->id)->sole();

        $recorded = DB::transaction(fn (): bool => $this->app->make(ClassRecords::class)->record($found, $this->getDetails($found)));

        $this->assertTrue($recorded);
        $this->assertNotNull($this->fresh($class)->recorded_at);
    }

    /**
     * The course of a class, as the record reads it.
     *
     * @param  Event  $class  The class.
     * @return CourseDetails Its course, as it stands.
     */
    private function getDetails(Event $class): CourseDetails
    {
        $key = (int) $class->course_id;

        return $this->app->make(CourseRepository::class)->getByKeys([$key])[$key];
    }
}
