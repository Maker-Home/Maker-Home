<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Tasks\TaskRecordType;
use App\Jobs\Registrations\AnnounceAttendanceDue;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Registrations\AttendanceDueAnnouncements;
use App\Services\Registrations\AttendanceDueNotices;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\InstructorsOfAttendanceDue;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * Attendance that is not submitted is chased (docs/design.md EVT-24, QUE-2, QUE-3): the organization's
 * number of days after a session ends, the job announces `session.attendanceDue` once for it,
 * however often it runs and however late, and each instructor is told by that hook, with the class's
 * title, its day and its roster's address; an event nobody teaches tells nobody. One submitted in time,
 * one canceled, a draft, one that takes no registrations here and one with no confirmed registration are
 * never due. The events role's task list holds such a session from its due moment until its attendance is
 * submitted. The setting moves the day. The migration passes over every session already ended when it
 * runs, which is then never due, while one that ends afterwards is told of once; it is run again inside
 * a transaction the test rolls back.
 */
final class AttendanceDueTest extends AttendanceTestCase
{
    public function test_an_event_that_comes_due_tells_each_instructor_once_and_announces_the_hook_once_also_where_the_job_runs_twice_or_late(): void
    {
        $session = $this->aClass();
        $teachers = [$this->people->person(), $this->people->person()];
        $this->teach($session, $teachers);
        $this->registered($session);
        $late = $this->aClass(5);
        $this->registered($late);
        $due = $this->dueAt($session);

        $this->runAt($due->modify('-1 minute'));
        $this->assertSame(0, $this->announcedAbout($session));
        $this->runAt($due->modify('+1 minute'));
        $this->runAt($due->modify('+2 minutes'));
        $this->assertSame(1, $this->announcedAbout($session));
        $this->assertSame(0, $this->announcedAbout($late), 'Its run is yet to come.');
        $this->runAt($due->modify('+3 days'));

        $this->assertSame(1, $this->announcedAbout($session), 'Announced once, however often the job runs.');
        $this->assertSame(1, $this->announcedAbout($late), 'A run days late announces what came due meanwhile, once.');
        $this->assertSame([AttendanceDueNotices::DUE], array_map(static fn (NotificationEntry $entry): string => $entry->key, $this->app->make(NotificationCatalogue::class)->ofHook(HookName::SessionAttendanceDue)));
        $entry = $this->entry();
        $this->assertFalse($entry->canBeTurnedOff);
        $this->app->make(MarkedFrontends::class)->onFile('https://members.example.org/');
        $this->travelTo(CarbonImmutable::instance($due->modify('+1 minute')));
        $targets = $this->app->make(InstructorsOfAttendanceDue::class)->getTargets($entry, $this->hook($session));
        $names = array_map(static fn (NotificationTarget $target): string => $target->parameters['name'], $targets);
        sort($names);
        $expected = array_map(static fn (Person $person): string => $person->display_name, $teachers);
        sort($expected);
        $this->assertSame($expected, $names, 'Each instructor is told.');
        $this->assertSame($this->app->make(SessionRepository::class)->rulesOf($session)->title, $targets[0]->parameters['class']);
        $this->assertSame($this->app->make(SessionDays::class)->local($session->starts_at)->format('l, F j, Y'), $targets[0]->parameters['day']);
        $this->assertSame('https://members.example.org/portal/teaching/'.$session->public_id, $targets[0]->parameters['link']);
        $this->assertSame([], $this->app->make(InstructorsOfAttendanceDue::class)->getTargets($entry, $this->hook($late)), 'An event nobody teaches tells nobody.');
        $this->travelTo(CarbonImmutable::instance($this->app->make(SessionInstructors::class)->getAuthorizationEndsAt($session->ends_at)));
        $this->assertSame([], $this->app->make(InstructorsOfAttendanceDue::class)->getTargets($entry, $this->hook($session)), 'Its instructors, who reach the class no more, are told no more.');
    }

    public function test_one_submitted_in_time_tells_nobody(): void
    {
        $session = $this->aClass();
        $this->teach($session, [$this->people->person()]);
        $this->registered($session);
        $due = $this->dueAt($session);
        $this->travelTo($due->modify('-1 hour'));
        $this->assertInstanceOf(Session::class, $this->app->make(AttendanceSubmissions::class)->submit($session, ActedBy::person($this->people->withSignIn())));

        $this->runAt($due->modify('+1 hour'));

        $this->assertSame(0, $this->announcedAbout($session));
        $this->assertNull($this->item($session));
    }

    public function test_a_canceled_event_a_draft_one_not_taking_registrations_here_and_one_with_no_confirmed_registration_are_not_due(): void
    {
        $canceled = $this->aClass();
        $this->registered($canceled);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The instructor is away.'));
        $draft = $this->sessions->event('Draft class', [$this->category], SessionFixture::area($this->ground->area()), $this->at(3), ['programId' => $this->ground->membersProgram($this->money(0), 10)->id], publish: false);
        $nobodyRegisters = $this->sessions->event('Meetup', [$this->category], SessionFixture::area($this->ground->area()), $this->at(3), ['registration' => SessionRegistration::None]);
        $none = $this->aClass();
        $member = $this->member(null);
        $registration = $this->registered($none, $member);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Registrations::class)->cancel($registration, ActedBy::person($member), false, 'Cannot come.'));

        $this->runAt($this->dueAt($none)->modify('+1 day'));

        foreach (['canceled' => $canceled, 'draft' => $draft, 'nobody registers' => $nobodyRegisters, 'no confirmed registration' => $none] as $what => $session) {
            $this->assertSame(0, $this->announcedAbout($session), $what);
            $this->assertNull($this->item($session), $what);
        }
    }

    public function test_the_task_list_holds_an_event_from_its_due_day_and_lets_it_go_when_its_attendance_is_submitted(): void
    {
        $session = $this->aClass();
        $this->registered($session);
        $due = $this->dueAt($session);
        $this->assertEquals($this->app->make(SessionDays::class)->movedByDays($session->ends_at->toDateTimeImmutable(), 2), $due, 'Two days after the class ends.');

        $this->travelTo($due->modify('-1 minute'));
        $this->assertNull($this->item($session));
        $this->travelTo($due->modify('+1 minute'));
        $item = $this->item($session);
        $this->assertNotNull($item);
        $this->assertSame(TaskRecordType::Event, $item->type);
        $this->assertNull($item->person);
        $this->assertEquals($due, $item->since);
        $this->assertSame(count($this->taskList()->list()), $this->taskList()->count());

        $this->assertInstanceOf(Session::class, $this->app->make(AttendanceSubmissions::class)->submit($session, ActedBy::person($this->people->withSignIn())));

        $this->assertNull($this->item($session), 'Submitting takes it out.');
    }

    public function test_the_setting_moves_the_day(): void
    {
        $session = $this->aClass();
        $this->registered($session);
        $this->settings->set(RegistrationSettings::ATTENDANCE_DUE_DAYS, 4);
        $due = $this->app->make(SessionDays::class)->movedByDays($session->ends_at, 4);

        $this->runAt($due->modify('-1 day'));
        $this->assertSame(0, $this->announcedAbout($session));
        $this->assertNull($this->item($session));
        $this->runAt($due->modify('+1 minute'));

        $this->assertSame(1, $this->announcedAbout($session));
        $this->assertNotNull($this->item($session));
    }

    public function test_the_job_is_scheduled_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(AnnounceAttendanceDue::class, $this->app->make(SchedulableJobs::class)->all());
        $session = $this->aClass();
        $this->registered($session);
        $this->travelTo($this->dueAt($session)->modify('+1 minute'));

        $this->app->call([new AnnounceAttendanceDue, 'handle']);

        $this->assertSame(1, $this->announcedAbout($session));
    }

    /**
     * The moment a session's attendance comes due by the starting setting: two days after it ends.
     *
     * @param  Session  $session  The class.
     */
    private function dueAt(Session $session): \DateTimeImmutable
    {

        return $this->app->make(SessionDays::class)->movedByDays($session->ends_at, RegistrationSettings::DEFAULT_ATTENDANCE_DUE_DAYS);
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
     * How many hooks `session.attendanceDue` the outbox holds about a session.
     *
     * @param  Session  $session  The session.
     */
    private function announcedAbout(Session $session): int
    {
        return DB::table('hook_outbox')->where('name', HookName::SessionAttendanceDue->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count();
    }

    /**
     * The hook about a session, as the notifications part is handed it.
     *
     * @param  Session  $session  The session.
     */
    private function hook(Session $session): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), HookName::SessionAttendanceDue, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, null, null);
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
     * A session's item in the task list of attendance due, as it stands now; null where it is none.
     *
     * @param  Session  $session  The session.
     *
     * @phpstan-impure
     */
    private function item(Session $session): ?TaskDetails
    {
        return $this->taskList()->find($session->publicId());
    }
}
