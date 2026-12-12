<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventResources;
use App\Support\ActedBy;
use App\Support\Events\CalendarViewer;
use Illuminate\Support\Facades\DB;

/**
 * A class keeps an instructor who is no longer certified to teach its course, and its admin's answer
 * says who (docs/design.md CERT-11, CERT-6, CERT-9): an instructor whose holding of the course's
 * instructor certification expired or was revoked is named, one whose holding counts is not, an event of
 * no course names nobody, and the rows of a page of events are answered in the same statements however many
 * it holds.
 */
final class InstructorsNotCertifiedTest extends EventsTestCase
{
    public function test_an_instructor_whose_holding_expired_or_was_revoked_is_named_and_one_whose_holding_counts_is_not(): void
    {
        [, $as] = $this->admin();
        $class = $this->aClass();
        $revoked = $this->people->person();
        $expired = $this->people->person();
        $this->onCourseList($class, [$revoked, $expired]);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($class, [$revoked, $expired]));
        $this->assertSame([], $this->notCertified($class, $as), 'Both are certified while their holdings count.');
        $this->shorten($class, 10);
        $this->app->make(CertificationHoldings::class)->revoke($this->holdingOf($class, $revoked), ActedBy::system(), 'No longer teaches safely.');
        $this->assertSame([$revoked->public_id], $this->notCertified($class, $as));

        $this->travelTo(now()->addDays(12));
        $counts = $this->people->person();
        $this->onCourseList($class, [$counts]);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($class, [$revoked, $expired, $counts]));
        [, $as] = $this->admin();

        $this->assertEqualsCanonicalizing([$revoked->public_id, $expired->public_id], $this->notCertified($class, $as), 'The class keeps them, and says which are not certified now.');
        $general = $this->events->event('A meetup', [$this->ground->category()], self::elsewhere(), $this->at(30), publish: false);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($general, [$expired]));
        $this->assertSame([], $this->notCertified($general, $as), 'An event of no course names nobody.');
    }

    public function test_a_page_of_events_is_answered_in_the_same_statements_however_many_it_holds(): void
    {
        $pages = [];
        foreach ([2, 5] as $count) {
            $pages[$count] = [];
            for ($i = 0; $i < $count; $i++) {
                $class = $this->aClass();
                $teacher = $this->people->person();
                $revoked = $this->people->person();
                $this->onCourseList($class, [$teacher, $revoked]);
                $this->assertTrue($this->app->make(EventInstructors::class)->set($class, [$teacher, $revoked]));
                $this->app->make(CertificationHoldings::class)->revoke($this->holdingOf($class, $revoked), ActedBy::system(), 'No longer teaches safely.');
                $pages[$count][] = $this->fresh($class);
            }
        }
        $resources = $this->app->make(EventResources::class);
        $resources->calendar($pages[2], new CalendarViewer(null), everyEvent: true);
        $resources->calendar($pages[5], new CalendarViewer(null), everyEvent: true);

        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $counts = [];
        foreach ($pages as $count => $events) {
            $statements = 0;
            $managed = $resources->calendar($events, new CalendarViewer(null), everyEvent: true);
            $counts[$count] = $statements;
            $this->assertCount(1, $managed[0]->instructorsNotCertified ?? [], 'One of each class\'s two instructors is no longer certified.');
        }
        $this->assertSame($counts[2], $counts[5], 'The same statements for two events as for five, as the rows of a list.');
    }

    /**
     * A class of a course of its own, a few weeks off.
     */
    private function aClass(): Event
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));

        return $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(40), ['courseId' => $course->id]);
    }

    /**
     * Give a class's course's instructor certification a validity period of some days, renewal opening on
     * its last day.
     *
     * @param  Event  $class  The class.
     * @param  int  $days  The days.
     */
    private function shorten(Event $class, int $days): void
    {
        $certification = $this->certificationOf($class);
        DB::transaction(static function () use ($certification, $days): void {
            $certification->validity_days = $days;
            $certification->renewal_opens_days = 1;
            $certification->save();
        });
    }

    /**
     * A class's course's instructor certification.
     *
     * @param  Event  $class  The class.
     */
    private function certificationOf(Event $class): Certification
    {
        return $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($class->course_id)->value('instructor_certification_id'))->firstOrFail();
    }

    /**
     * A person's holding of a class's course's instructor certification.
     *
     * @param  Event  $class  The class.
     * @param  Person  $person  The person.
     */
    private function holdingOf(Event $class, Person $person): CertificationHolding
    {
        return $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $this->certificationOf($class)->id)->firstOrFail();
    }

    /**
     * The instructors not certified now, as an admin reads the event.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The admin's headers.
     * @return list<string>
     */
    private function notCertified(Event $event, array $as): array
    {
        /** @var list<string> */
        return (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json('instructorsNotCertified');
    }
}
