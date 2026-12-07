<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Jobs\TeachingOffers\AnnounceTeacherNeeded;
use App\Jobs\TeachingOffers\SendTeacherNeededWarning;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventInstructors;
use App\Services\TeachingOffers\InstructorsOfTeacherNeeded;
use App\Services\TeachingOffers\TeacherNeededAnnouncements;
use App\Services\TeachingOffers\TeacherNeededWarning;
use App\Services\TeachingOffers\TeachingOfferReferenceHolder;
use App\Services\TeachingOffers\TeachingOffers;
use App\Services\TeachingOffers\TeachingOfferTables;
use App\Support\Notifications\NotificationTarget;
use App\Support\People\PersonMerge;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\TeachingOffers\TeachingOfferSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A course or a class that needs a teacher (docs/design.md EVT-18, W-51, QUE-2, QUE-3): the job announces
 * `course.teacherNeeded` or `event.teacherNeeded` once when it begins and not again while it lasts,
 * however often it runs, and again once it ends and begins anew; each of the course's instructors is told
 * by that hook, with the demand as a number and nobody's name. Inside the warning days before a class with
 * no instructor, the events role is told once. The events role's task list holds such a course or class while
 * it needs a teacher. The admin's list of events filters on it, in the statements the list already costs.
 * A class's claim is let go once it has an instructor, so it is announced again when it loses them. While
 * the offers' migration is pending, a course is read, the job announces nothing and a merge moves nothing.
 */
final class TeacherNeededTest extends TeachingOffersTestCase
{
    public function test_a_course_that_needs_a_teacher_is_announced_once_its_instructors_are_told_and_again_once_it_needs_one_anew(): void
    {
        $course = $this->neededCourse();
        [$teacher] = $this->teacherOf($course);

        $this->announce();
        $this->announce();
        $this->assertSame(1, $this->hookCount(HookName::CourseTeacherNeeded, 'courseId', $course->public_id), 'Announced once, however often the job runs.');

        $targets = $this->app->make(InstructorsOfTeacherNeeded::class)->targets($this->notice('course.teacherNeeded'), $this->hook(HookName::CourseTeacherNeeded, ['courseId' => $course->public_id]));
        $this->assertSame([$teacher->id], array_map(static fn (NotificationTarget $target): ?int => $target->recipient->person?->id, $targets));
        $this->assertSame('3', $targets[0]->parameters['wanted']);
        $this->assertSame($course->name, $targets[0]->parameters['course']);

        $class = $this->classIn($course, 48);
        $this->app->make(EventInstructors::class)->set($class, [$teacher]);
        $this->announce();
        $this->assertSame([], $this->app->make(InstructorsOfTeacherNeeded::class)->targets($this->notice('course.teacherNeeded'), $this->hook(HookName::CourseTeacherNeeded, ['courseId' => $course->public_id])), 'Nobody is told once it needs no teacher.');
        $this->assertSame(0, DB::table('teacher_needed_announcements')->where('course_id', $course->id)->count(), 'Its claim is let go.');

        $this->travelTo(CarbonImmutable::now()->addHours(49));
        for ($asked = 0; $asked < 3; $asked++) {
            $this->asked($course);
        }
        $this->announce();
        $this->assertSame(2, $this->hookCount(HookName::CourseTeacherNeeded, 'courseId', $course->public_id), 'Announced again once it needs one anew.');
        $this->travelBack();
    }

    public function test_a_class_with_no_instructor_is_announced_once_and_the_events_role_is_warned_once_inside_the_warning_days(): void
    {
        $course = $this->demandCourse();
        [$teacher] = $this->teacherOf($course);
        $far = $this->classIn($course, 24 * 10);
        $near = $this->classIn($course, 24 * 2);
        $taught = $this->classIn($course, 24 * 2);
        $this->app->make(EventInstructors::class)->set($taught, [$teacher]);

        $this->announce();
        $this->announce();

        $this->assertSame(1, $this->hookCount(HookName::EventTeacherNeeded, 'eventId', $far->public_id));
        $this->assertSame(1, $this->hookCount(HookName::EventTeacherNeeded, 'eventId', $near->public_id));
        $this->assertSame(0, $this->hookCount(HookName::EventTeacherNeeded, 'eventId', $taught->public_id), 'A class with an instructor needs none.');
        $this->assertSame([$near->public_id], $this->warningsPushed([$far, $near, $taught]), 'Only the class inside the warning days is warned of, once.');
        $targets = $this->app->make(InstructorsOfTeacherNeeded::class)->targets($this->notice('event.teacherNeeded'), $this->hook(HookName::EventTeacherNeeded, ['eventId' => $near->public_id, 'courseId' => $course->public_id]));
        $this->assertSame([$teacher->id], array_map(static fn (NotificationTarget $target): ?int => $target->recipient->person?->id, $targets));

        $this->settings->set(TeachingOfferSettings::WARNING_DAYS, 11);
        $this->announce();
        $this->assertSame([$near->public_id, $far->public_id], $this->warningsPushed([$far, $near, $taught]), 'The setting moves the warning.');
        $this->assertTrue($this->app->make(TeacherNeededWarning::class)->send($near->public_id));
        $this->app->make(EventInstructors::class)->set($near, [$teacher]);
        $this->assertFalse($this->app->make(TeacherNeededWarning::class)->send($near->public_id), 'A class given an instructor since is no warning.');
    }

    public function test_the_task_list_holds_a_course_and_a_class_while_each_needs_a_teacher(): void
    {
        $course = $this->neededCourse();
        $other = $this->demandCourse();
        [$teacher] = $this->teacherOf($other);
        $class = $this->classIn($other, 48);
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::NeedsTeacher);
        $this->assertNotNull($taskList);
        $reader = $taskList->reader();

        $this->assertNotNull($reader->find($course->publicId()));
        $this->assertNotNull($reader->find($class->publicId()));
        $this->assertSame('Events', TaskListKey::NeedsTeacher->startingRole());

        $this->classIn($course, 72);
        $this->app->make(EventInstructors::class)->set($class, [$teacher]);
        $this->assertNull($reader->find($course->publicId()), 'A course with a class coming leaves.');
        $this->assertNull($reader->find($class->publicId()), 'A class given an instructor leaves.');
    }

    public function test_the_admins_list_of_events_filters_on_a_teacher_needed_in_the_statements_it_costs(): void
    {
        $course = $this->demandCourse();
        [$teacher] = $this->teacherOf($course);
        $needing = $this->classIn($course, 48);
        $taught = $this->classIn($course, 50);
        $this->app->make(EventInstructors::class)->set($taught, [$teacher]);
        [, $asAdmin] = $this->eventsAdmin();
        $list = fn (string $query): array => array_column((array) $this->callOperation('GET', '/api/v1/events?state=draft,published,private,canceled&courseId='.$course->public_id.$query, headers: $asAdmin)->assertStatus(200)->json('items'), 'id');

        $this->assertSame([$needing->public_id], $list('&needsTeacher=true'));
        $this->assertSame([$taught->public_id], $list('&needsTeacher=false'));
        $this->callOperation('GET', '/api/v1/events?needsTeacher=maybe', headers: $asAdmin)->assertStatus(400);

        $list('');
        $plain = $this->statementsOf(static fn (): array => $list(''));
        $filtered = $this->statementsOf(static fn (): array => $list('&needsTeacher=false'));
        $this->assertSame($plain, $filtered, 'The filter is in the list\'s own statement.');
    }

    public function test_the_job_is_scheduled_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(AnnounceTeacherNeeded::class, $this->app->make(SchedulableJobs::class)->all());
        $course = $this->neededCourse();

        $this->app->call([new AnnounceTeacherNeeded, 'handle']);

        $this->assertSame(1, $this->hookCount(HookName::CourseTeacherNeeded, 'courseId', $course->public_id));
    }

    public function test_a_course_s_demand_is_read_while_the_migration_of_the_offers_is_pending(): void
    {
        $course = $this->neededCourse();
        $admin = $this->demandAdmin();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE teaching_offers');
            });
            $this->app->instance(TeachingOfferTables::class, new TeachingOfferTables($this->app->make(ConnectionResolverInterface::class)));

            $demand = $this->demandOf($course, $admin);
            $this->assertSame(0, $demand['openOfferCount']);
            $this->assertTrue($demand['needsTeacher']);
            $this->assertInstanceOf(Course::class, $course);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(TeachingOfferTables::class);
        }
    }

    public function test_a_class_s_claim_is_let_go_once_it_has_an_instructor_and_it_is_announced_again_when_it_loses_them(): void
    {
        $course = $this->demandCourse();
        [$teacher] = $this->teacherOf($course);
        $class = $this->classIn($course, 24 * 10);
        $this->announce();
        $this->assertSame(1, $this->hookCount(HookName::EventTeacherNeeded, 'eventId', $class->public_id));

        $this->app->make(EventInstructors::class)->set($class, [$teacher]);
        $this->announce();
        $this->assertSame(0, DB::table('teacher_needed_announcements')->where('event_id', $class->id)->count(), 'Its claim is let go.');

        $this->app->make(EventInstructors::class)->set($class, []);
        $this->announce();
        $this->assertSame(2, $this->hookCount(HookName::EventTeacherNeeded, 'eventId', $class->public_id), 'Announced again once it needs one anew.');
    }

    public function test_while_the_migration_of_the_offers_is_pending_the_job_announces_nothing_and_a_merge_moves_nothing(): void
    {
        $this->neededCourse();
        $this->classIn($this->demandCourse(), 48);
        [$kept] = $this->signedIn();
        [$merged] = $this->signedIn();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE teacher_needed_announcements, teaching_offers');
            });
            $tables = new TeachingOfferTables($this->app->make(ConnectionResolverInterface::class));
            $this->app->instance(TeachingOfferTables::class, $tables);
            $this->app->forgetInstance(TeacherNeededAnnouncements::class);

            $this->assertSame(0, $this->app->make(TeacherNeededAnnouncements::class)->announce());
            (new TeachingOfferReferenceHolder($this->app->make(TeachingOffers::class), $tables))->moveReferences(new PersonMerge($merged, $kept, null));
            $this->assertFalse(Schema::hasTable('teaching_offers'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(TeachingOfferTables::class);
            $this->app->forgetInstance(TeacherNeededAnnouncements::class);
        }
    }

    /**
     * Run the announcement now.
     */
    private function announce(): void
    {
        $this->app->make(TeacherNeededAnnouncements::class)->announce();
    }

    /**
     * How many hooks of a name the outbox holds whose id has a value.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $field  The id's name.
     * @param  string  $value  Its value.
     */
    private function hookCount(HookName $name, string $field, string $value): int
    {
        return count($this->hooksWith($name, $field, $value));
    }

    /**
     * Of some classes, those whose warning was pushed, in the order pushed.
     *
     * @param  list<Event>  $classes  The classes looked for.
     * @return list<string>
     */
    private function warningsPushed(array $classes): array
    {
        $ids = array_map(static fn (Event $event): string => $event->public_id, $classes);
        $found = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%SendTeacherNeededWarning%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendTeacherNeededWarning::class]]) : null;
            if ($job instanceof SendTeacherNeededWarning && in_array($job->eventId, $ids, true)) {
                $found[] = $job->eventId;
            }
        }

        return $found;
    }
}
