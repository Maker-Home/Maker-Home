<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Jobs\Events\RecordWhatClassesRanAt;
use App\Models\Events\EventCategoryLink;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A class keeps a record of what it ran at (docs/design.md EVT-1, P6, P7): a class follows its course until
 * it is over or canceled, and then its course's name, text, categories, who can attend, the waiver, prices,
 * materials fee, length and seats are written once onto it, with the moment, and are answered from then on
 * whatever the course becomes. A change of a course records its classes that are over first; a cancel
 * records in its own transaction; the scheduled job records what is over and does nothing the second time;
 * the migration records the classes over when it runs; and a general event keeps no record.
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
        [, $courses] = $this->signedIn([Permission::EventsCourseManage, Permission::EventsCourseView]);
        $this->assertNull($this->fresh($past)->recorded_at, 'Nothing is recorded until it is needed.');

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['name' => 'Renamed course', 'memberPrice' => ['amount' => 1500, 'currency' => $this->money(0)->currency], 'seats' => 4], $courses)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/events/'.$past->public_id)->assertStatus(200)
            ->assertJsonPath('title', $course->name)->assertJsonPath('prices.member.amount', 1000)->assertJsonPath('prices.nonmember.amount', 2000)
            ->assertJsonPath('prices.materialsFee.amount', 300)->assertJsonPath('seats.limit', 12)->assertJsonPath('categories.0.id', $category->id);
        $this->callOperation('GET', '/api/v1/events/'.$past->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('recordedAt', self::iso($changed))->assertJsonPath('lengthSeconds', 10800);
        $this->callOperation('GET', '/api/v1/events/'.$coming->public_id)->assertStatus(200)
            ->assertJsonPath('title', 'Renamed course')->assertJsonPath('prices.member.amount', 1500)->assertJsonPath('seats.limit', 4);
        $this->callOperation('GET', '/api/v1/events/'.$coming->public_id, headers: $as)->assertStatus(200)->assertJsonPath('recordedAt', null);

        $this->travelTo($later);
        [, $courses] = $this->signedIn([Permission::EventsCourseManage, Permission::EventsCourseView]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['memberPrice' => ['amount' => 1700, 'currency' => $this->money(0)->currency]], $courses)->assertStatus(200);
        $kept = $this->fresh($past);
        $this->assertSame([1000, $changed->getTimestamp()], [$kept->member_price_amount, $kept->recorded_at?->getTimestamp()], 'Recorded once, and never again.');
    }

    public function test_a_canceled_class_is_recorded_at_its_cancel(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(800), $this->money(1600), $this->money(0));
        $class = $this->events->event('Called off', [$this->ground->category()], self::elsewhere(), $this->at(4), ['courseId' => $course->id]);
        $canceled = $this->at(1, 9);
        $this->travelTo($canceled);
        [, $as] = $this->admin();

        $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/cancellation', ['reason' => 'The instructor is ill.'], $as)->assertStatus(200)
            ->assertJsonPath('state', 'canceled')->assertJsonPath('recordedAt', self::iso($canceled));
        $this->ground->changeCourse($course, 'Other words.', $this->money(9900), 2);

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)
            ->assertJsonPath('prices.member.amount', 800)->assertJsonPath('seats.limit', 12)->assertJsonPath('description', $course->description);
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
        $this->assertSame([$course->name, 1200, 2400, 500, 12, 10800, $ran->getTimestamp()], [$recorded->title, $recorded->member_price_amount, $recorded->nonmember_price_amount, $recorded->materials_fee_amount, $recorded->seat_limit, $recorded->length_seconds, $recorded->recorded_at?->getTimestamp()]);
        $this->assertNull($this->fresh($coming)->recorded_at);
        $this->assertSame($generalBefore, $this->fresh($general)->getAttributes(), 'A general event states its own and keeps no record.');
        $links = $this->stored(EventCategoryLink::class)->where('event_id', $past->id)->count();
        $this->assertSame(1, $links);

        $this->travelTo($later);
        $this->ground->changeCourse($course, 'Other words.', $this->money(100), 3);
        [$second] = $this->runCommand('mh:scheduling:run-job', ['job' => RecordWhatClassesRanAt::key()]);
        $this->assertSame(0, $second);
        $again = $this->fresh($past);
        $this->assertSame([1200, 12, $ran->getTimestamp()], [$again->member_price_amount, $again->seat_limit, $again->recorded_at?->getTimestamp()]);
        $this->assertSame($links, $this->stored(EventCategoryLink::class)->where('event_id', $past->id)->count());
    }

    public function test_the_migration_records_the_classes_already_over_from_their_course_as_it_stands(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(1100), $this->money(2200), $this->money(0));
        $category = $this->ground->category();
        $past = $this->events->event('Over before', [$category], self::elsewhere(), $this->at(-3), ['courseId' => $course->id], publish: false);
        $coming = $this->events->event('Still to come', [$category], self::elsewhere(), $this->at(5), ['courseId' => $course->id]);
        $window = $this->app->make(MigrationWindow::class);
        $migrated = $this->at(1, 0);
        $this->travelTo($migrated);
        $this->ground->changeCourse($course, 'As it stands now.', $this->money(1300), 9);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                // The rows as they stood before the migration: no class holds a record.
                DB::statement('ALTER TABLE events DROP CONSTRAINT events_rules_of_a_general_event_alone');
                DB::statement('ALTER TABLE events DROP CONSTRAINT events_prices_and_seats_of_a_general_event_alone');
                DB::statement('DELETE FROM event_category_links WHERE event_id IN (SELECT id FROM events WHERE course_id IS NOT NULL)');
                DB::statement('DELETE FROM event_age_lines WHERE event_id IN (SELECT id FROM events WHERE course_id IS NOT NULL)');
                DB::statement('UPDATE events SET title = NULL, description = NULL, audience = NULL, waiver_asked = NULL, seat_limit = NULL, member_price_amount = NULL, member_price_currency = NULL, nonmember_price_amount = NULL, nonmember_price_currency = NULL, materials_fee_amount = NULL, materials_fee_currency = NULL, length_seconds = NULL WHERE course_id IS NOT NULL');
                DB::statement('ALTER TABLE events DROP COLUMN recorded_at');
                DB::statement('ALTER TABLE events ADD CONSTRAINT events_rules_of_a_general_event_alone CHECK ((course_id IS NULL) = (title IS NOT NULL) AND (course_id IS NULL) = (description IS NOT NULL) AND (course_id IS NULL) = (audience IS NOT NULL) AND (course_id IS NULL) = (waiver_asked IS NOT NULL))');
                DB::statement('ALTER TABLE events ADD CONSTRAINT events_prices_and_seats_of_a_general_event_alone CHECK (course_id IS NULL OR (seat_limit IS NULL AND member_price_amount IS NULL AND member_price_currency IS NULL AND nonmember_price_amount IS NULL AND nonmember_price_currency IS NULL AND materials_fee_amount IS NULL AND materials_fee_currency IS NULL AND length_seconds IS NULL))');
                (require database_path('migrations/2026_11_18_370101_record_what_a_class_ran_at.php'))->up();
            });

            $over = $this->fresh($past);
            $this->assertSame([$course->name, 'As it stands now.', 1300, 9], [$over->title, $over->description, $over->member_price_amount, $over->seat_limit], 'From the course as it stands when the migration runs.');
            $this->assertSame($migrated->getTimestamp(), $over->recorded_at?->getTimestamp());
            $this->assertNull($this->fresh($coming)->recorded_at);
        } finally {
            DB::rollBack();
        }
    }
}
