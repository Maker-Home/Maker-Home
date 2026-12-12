<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Events\EventRegistration;
use App\Enums\Tasks\TaskRecordType;
use App\Jobs\Registrations\AnnounceAttendanceDue;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Services\Registrations\AttendanceDueAnnouncements;
use App\Services\Registrations\AttendanceDueNotices;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\InstructorsOfAttendanceDue;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;

/**
 * Attendance that is not submitted is chased (docs/design.md EVT-24, QUE-2, QUE-3): the organization's
 * number of days after a class's last meeting ends, the job announces `event.attendanceDue` once for it,
 * however often it runs and however late, and each instructor is told by that hook, with the class's
 * title, its day and its roster's address; an event nobody teaches tells nobody. One submitted in time,
 * one canceled, a draft, one that takes no registrations here and one with no confirmed registration are
 * never due. The events role's task list holds such an event from its due moment until its attendance is
 * submitted. The setting moves the day. The migration passes over every event already ended when it
 * runs, which is then never due, while one that ends afterwards is told of once; it is run again inside
 * a transaction the test rolls back.
 */
final class AttendanceDueTest extends AttendanceTestCase
{
    /** The migration that makes the table of claims and passes over what had ended, by its file name. */
    private const string MIGRATION = '2026_11_18_431101_add_attendance_due_announcements.php';

    public function test_an_event_that_comes_due_tells_each_instructor_once_and_announces_the_hook_once_also_where_the_job_runs_twice_or_late(): void
    {
        $class = $this->aClass();
        $teachers = [$this->people->person(), $this->people->person()];
        $this->teach($class, $teachers);
        $this->registered($class);
        $late = $this->aClass(5);
        $this->registered($late);
        $due = $this->dueAt($class);

        $this->runAt($due->modify('-1 minute'));
        $this->assertSame(0, $this->announcedAbout($class));
        $this->runAt($due->modify('+1 minute'));
        $this->runAt($due->modify('+2 minutes'));
        $this->assertSame(1, $this->announcedAbout($class));
        $this->assertSame(0, $this->announcedAbout($late), 'Its run is yet to come.');
        $this->runAt($due->modify('+3 days'));

        $this->assertSame(1, $this->announcedAbout($class), 'Announced once, however often the job runs.');
        $this->assertSame(1, $this->announcedAbout($late), 'A run days late announces what came due meanwhile, once.');
        $this->assertSame([AttendanceDueNotices::DUE], array_map(static fn (NotificationEntry $entry): string => $entry->key, $this->app->make(NotificationCatalogue::class)->ofHook(HookName::EventAttendanceDue)));
        $entry = $this->entry();
        $this->assertFalse($entry->canBeTurnedOff);
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, 'https://members.example.org/');
        $this->travelTo(CarbonImmutable::instance($due->modify('+1 minute')));
        $targets = $this->app->make(InstructorsOfAttendanceDue::class)->getTargets($entry, $this->hook($class));
        $names = array_map(static fn (NotificationTarget $target): string => $target->parameters['name'], $targets);
        sort($names);
        $expected = array_map(static fn (Person $person): string => $person->display_name, $teachers);
        sort($expected);
        $this->assertSame($expected, $names, 'Each instructor is told.');
        $first = $this->meetings($class)[0];
        $this->assertSame($this->app->make(EventRepository::class)->rulesOf($class)->title, $targets[0]->parameters['class']);
        $this->assertSame($this->app->make(EventDays::class)->local($first->starts_at)->format('l, F j, Y'), $targets[0]->parameters['day']);
        $this->assertSame('https://members.example.org/portal/teaching/'.$class->public_id, $targets[0]->parameters['link']);
        $this->assertSame([], $this->app->make(InstructorsOfAttendanceDue::class)->getTargets($entry, $this->hook($late)), 'An event nobody teaches tells nobody.');
        $meetings = $this->meetings($class);
        $this->travelTo(CarbonImmutable::instance($this->app->make(EventInstructors::class)->getAuthorizationEndsAt($meetings[count($meetings) - 1]->ends_at)));
        $this->assertSame([], $this->app->make(InstructorsOfAttendanceDue::class)->getTargets($entry, $this->hook($class)), 'Its instructors, who reach the class no more, are told no more.');
    }

    public function test_one_submitted_in_time_tells_nobody(): void
    {
        $class = $this->aClass();
        $this->teach($class, [$this->people->person()]);
        $this->registered($class);
        $due = $this->dueAt($class);
        $this->travelTo($due->modify('-1 hour'));
        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($class, ActedBy::person($this->people->withSignIn())));

        $this->runAt($due->modify('+1 hour'));

        $this->assertSame(0, $this->announcedAbout($class));
        $this->assertNull($this->item($class));
    }

    public function test_a_canceled_event_a_draft_one_not_taking_registrations_here_and_one_with_no_confirmed_registration_are_not_due(): void
    {
        $canceled = $this->aClass();
        $this->registered($canceled);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($canceled, 'The instructor is away.'));
        $draft = $this->events->event('Draft class', [$this->category], EventFixture::area($this->ground->area()), $this->at(3), ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id], publish: false);
        $nobodyRegisters = $this->events->event('Meetup', [$this->category], EventFixture::area($this->ground->area()), $this->at(3), ['registration' => EventRegistration::None]);
        $none = $this->aClass();
        $member = $this->member(null);
        $registration = $this->registered($none, $member);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Registrations::class)->cancel($registration, ActedBy::person($member), false, 'Cannot come.'));

        $this->runAt($this->dueAt($none)->modify('+1 day'));

        foreach (['canceled' => $canceled, 'draft' => $draft, 'nobody registers' => $nobodyRegisters, 'no confirmed registration' => $none] as $what => $event) {
            $this->assertSame(0, $this->announcedAbout($event), $what);
            $this->assertNull($this->item($event), $what);
        }
    }

    public function test_the_task_list_holds_an_event_from_its_due_day_and_lets_it_go_when_its_attendance_is_submitted(): void
    {
        $class = $this->aClass(meetings: 2);
        $this->registered($class);
        $due = $this->dueAt($class);
        $this->assertEquals($this->app->make(EventDays::class)->movedByDays($this->meetings($class)[1]->ends_at, 2), $due, 'Two days after the last meeting ends.');

        $this->travelTo($due->modify('-1 minute'));
        $this->assertNull($this->item($class));
        $this->travelTo($due->modify('+1 minute'));
        $item = $this->item($class);
        $this->assertNotNull($item);
        $this->assertSame(TaskRecordType::Event, $item->type);
        $this->assertNull($item->person);
        $this->assertEquals($due, $item->since);
        $this->assertSame(count($this->taskList()->list()), $this->taskList()->count());

        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($class, ActedBy::person($this->people->withSignIn())));

        $this->assertNull($this->item($class), 'Submitting takes it out.');
    }

    public function test_the_setting_moves_the_day(): void
    {
        $class = $this->aClass();
        $this->registered($class);
        $this->settings->set(RegistrationSettings::ATTENDANCE_DUE_DAYS, 4);
        $due = $this->app->make(EventDays::class)->movedByDays($this->meetings($class)[0]->ends_at, 4);

        $this->runAt($due->modify('-1 day'));
        $this->assertSame(0, $this->announcedAbout($class));
        $this->assertNull($this->item($class));
        $this->runAt($due->modify('+1 minute'));

        $this->assertSame(1, $this->announcedAbout($class));
        $this->assertNotNull($this->item($class));
    }

    public function test_the_migration_passes_over_an_event_already_ended_and_one_ended_after_it_is_told_once(): void
    {
        $ended = $this->aClass(1);
        $this->teach($ended, [$this->people->person()]);
        $this->registered($ended);
        $coming = $this->aClass(10);
        $this->teach($coming, [$this->people->person()]);
        $this->registered($coming);
        $this->travelTo(CarbonImmutable::instance($this->meetings($ended)[0]->ends_at)->addHour());
        DB::beginTransaction();
        try {
            $this->migrateAgain();
            $this->afterTheMigration($ended, $coming);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * What holds once the migration ran with one event ended and one still to come.
     *
     * @param  Event  $ended  The event that had ended.
     * @param  Event  $coming  The event still to come.
     */
    private function afterTheMigration(Event $ended, Event $coming): void
    {

        $this->assertSame([$ended->id => true], DB::table('attendance_due_announcements')->whereIn('event_id', [$ended->id, $coming->id])->pluck('passed_over', 'event_id')->all());
        $this->runAt($this->dueAt($ended)->modify('+1 minute'));
        $this->assertSame(0, $this->announcedAbout($ended), 'An event passed over is not told of.');
        $this->assertNull($this->item($ended), 'Nor is it in the list.');
        $this->runAt($this->dueAt($coming)->modify('+1 minute'));
        $this->runAt($this->dueAt($coming)->modify('+1 day'));

        $this->assertSame(0, $this->announcedAbout($ended));
        $this->assertNull($this->item($ended));
        $this->assertSame(1, $this->announcedAbout($coming), 'An event that ends after the migration is told once.');
        $this->assertNotNull($this->item($coming));
        $this->assertSame([$ended->id => true, $coming->id => false], DB::table('attendance_due_announcements')->whereIn('event_id', [$ended->id, $coming->id])->orderBy('event_id')->pluck('passed_over', 'event_id')->all());
    }

    public function test_the_job_is_scheduled_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(AnnounceAttendanceDue::class, $this->app->make(SchedulableJobs::class)->all());
        $class = $this->aClass();
        $this->registered($class);
        $this->travelTo($this->dueAt($class)->modify('+1 minute'));

        $this->app->call([new AnnounceAttendanceDue, 'handle']);

        $this->assertSame(1, $this->announcedAbout($class));
    }

    /**
     * The moment a class's attendance comes due by the starting setting: two days after its last meeting ends.
     *
     * @param  Event  $class  The class.
     */
    private function dueAt(Event $class): \DateTimeImmutable
    {
        $meetings = $this->meetings($class);

        return $this->app->make(EventDays::class)->movedByDays($meetings[count($meetings) - 1]->ends_at, RegistrationSettings::DEFAULT_ATTENDANCE_DUE_DAYS);
    }

    /**
     * Run the migration that makes the table of claims again, as an upgrade of a database in use runs it,
     * inside the transaction the test rolls back.
     */
    private function migrateAgain(): void
    {
        $this->app->make(MigrationWindow::class)->during(static function (): void {
            DB::statement('DROP INDEX events_attendance_may_come_due');
            DB::statement('DROP TABLE attendance_due_announcements');
            (require database_path('migrations/'.self::MIGRATION))->up();
        });
    }

    /**
     * Run the announcement at a moment.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function runAt(\DateTimeImmutable $at): void
    {
        $this->travelTo(CarbonImmutable::instance($at));
        $this->app->make(AttendanceDueAnnouncements::class)->announce();
    }

    /**
     * How many hooks `event.attendanceDue` the outbox holds about an event.
     *
     * @param  Event  $event  The event.
     */
    private function announcedAbout(Event $event): int
    {
        return DB::table('hook_outbox')->where('name', HookName::EventAttendanceDue->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->count();
    }

    /**
     * The hook about an event, as the notifications part is handed it.
     *
     * @param  Event  $event  The event.
     */
    private function hook(Event $event): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), HookName::EventAttendanceDue, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], [], [], null, null, null);
    }

    /**
     * The notice of the catalogue.
     */
    private function entry(): NotificationEntry
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find(AttendanceDueNotices::DUE);
        $this->assertNotNull($entry);

        return $entry;
    }

    /**
     * The task list of attendance due, as it is declared.
     */
    private function taskList(): TaskListReader
    {
        return $this->app->make(TaskListDeclarations::class)->find(TaskListKey::AttendanceDue)?->reader() ?? throw new \LogicException('The list of attendance due is declared.');
    }

    /**
     * An event's item in the task list of attendance due, as it stands now; null where it is none.
     *
     * @param  Event  $event  The event.
     *
     * @phpstan-impure
     */
    private function item(Event $event): ?TaskDetails
    {
        return $this->taskList()->find($event->publicId());
    }
}
