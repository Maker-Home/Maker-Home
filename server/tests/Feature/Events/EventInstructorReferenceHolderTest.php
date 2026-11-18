<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Services\Events\EventInstructorReferenceHolder;
use App\Services\Events\EventInstructors;
use App\Support\People\PersonMerge;
use Illuminate\Support\Facades\DB;

/**
 * Who teaches each event as a holder of references to people, on its own (docs/design.md MEM-14, EVT-11):
 * nothing of it stands in a merge's way; a merge moves each class the person merged teaches to the
 * person kept and removes the row where the person kept teaches it already; and another person's rows
 * stay.
 */
final class EventInstructorReferenceHolderTest extends EventsTestCase
{
    public function test_a_merge_moves_each_class_to_the_person_kept_once_and_leaves_another_persons(): void
    {
        $from = $this->people->person();
        $to = $this->people->person();
        $other = $this->people->person();
        $onlyFrom = $this->aClass(2);
        $both = $this->aClass(5);
        $this->onCourseList($onlyFrom, [$from, $other]);
        $this->onCourseList($both, [$from, $to]);
        $instructors = $this->app->make(EventInstructors::class);
        $this->assertTrue($instructors->set($onlyFrom, [$from, $other]));
        $this->assertTrue($instructors->set($both, [$from, $to]));
        $holder = $this->app->make(EventInstructorReferenceHolder::class);
        $merge = new PersonMerge($from, $to, null);

        $this->assertNull($holder->refusalToMerge($merge));
        DB::transaction(static function () use ($holder, $merge): void {
            $holder->moveReferences($merge);
        });

        $rows = fn (Event $event): array => $this->stored(EventInstructor::class)->where('event_id', $event->id)->orderBy('person_id')->pluck('person_id')->map(intval(...))->all();
        $this->assertSame([$to->id, $other->id], $rows($onlyFrom), 'The class moves to the person kept, and another person keeps theirs.');
        $this->assertSame([$to->id], $rows($both), 'A class both taught is taught once.');
        $this->assertSame(0, $this->stored(EventInstructor::class)->where('person_id', $from->id)->count());
    }

    /**
     * A published class open to everyone, some days from now.
     *
     * @param  int  $days  How many days from now it starts.
     */
    private function aClass(int $days): Event
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));

        return $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at($days), ['courseId' => $course->id]);
    }
}
