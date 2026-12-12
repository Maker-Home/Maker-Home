<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\RespondToModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Class time card of a class's attendance page and the form that corrects a time (docs/design.md
 * INS-1, INS-2), with the client faked: the card with times recorded, not recorded and corrected, and
 * Submit reading Submit attendance and end class; no card where the list gives no entry, as for a class
 * that is not timed, and Submit reading Submit attendance; no card without the permission to read the times; Edit only with the permission to
 * correct; the form filled; the call as sent, a time emptied sent as null, through the reauthentication;
 * a refusal shown by its field; and 'Class time corrected' said once.
 */
final class ClassTimeScreensTest extends EventsScreenTestCase
{
    /**
     * The meeting's scheduled start: yesterday at six in the evening, where the organization is.
     */
    private static function evening(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('yesterday 18:00', new \DateTimeZone(self::ZONE));
    }

    /**
     * A moment as the API writes it, some minutes after the meeting's scheduled start.
     *
     * @param  string  $relative  How far after, as PHP reads it (`+4 minutes +30 seconds`).
     */
    private static function after(string $relative): string
    {
        return self::evening()->modify($relative)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * An entry as listEventTimeEntries answers it.
     *
     * @param  string  $word  The word the instructor's id is made from.
     * @param  string  $name  The instructor's name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function entry(string $word, string $name, array $fields = []): array
    {
        return [
            'etag' => '"rcafbb6725ce70cc3aad5706ac492ec4f"',
            'eventId' => self::EVENT, 'meetingId' => self::MEETING, 'instructor' => ['id' => A::id($word), 'etag' => '"r22f4753e8beaba2bdf6a564e63cbd7dd"', 'name' => $name],
            'scheduledStartsAt' => self::after('+0 minutes'), 'scheduledEndsAt' => self::after('+2 hours'),
            'startedAt' => null, 'stoppedAt' => null, 'correction' => null, ...$fields,
        ];
    }

    /**
     * Script the attendance page: the event, an empty roster, and, where given, the class's time entries.
     *
     * @param  ?list<array<string, mixed>>  $entries  The entries; null where the page must not ask for them.
     * @param  bool  $started  Whether its one meeting has started, so attendance can be submitted now.
     */
    private function scriptPage(?array $entries, bool $started = true): void
    {
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-3 days'), 'mayTakeAttendance' => true, 'maySubmitAttendance' => true], $started ? self::startedMeeting() : []));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/checkIns', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/walkInCodes', 200, A::list([]));
        if ($entries !== null) {
            $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/timeEntries', 200, A::list($entries));
        }
    }

    /**
     * The attendance page at the meeting.
     */
    private static function roster(): string
    {
        return 'http://localhost/admin/events/'.self::EVENT.'/attendance/meetings/'.self::MEETING;
    }

    /**
     * The form of one instructor's times.
     *
     * @param  string  $word  The word the instructor's id is made from.
     */
    private static function form(string $word): string
    {
        return self::roster().'/timeEntries/'.A::id($word);
    }

    /**
     * The entry of an instructor whose times were recorded and then corrected.
     *
     * @return array<string, mixed>
     */
    private static function corrected(): array
    {
        return self::entry('cara', 'Cara Corrected', [
            'startedAt' => self::after('+4 minutes +30 seconds'), 'stoppedAt' => self::after('+2 hours +10 minutes +15 seconds'),
            'correction' => ['reason' => 'Started on time; the button was pressed late.', 'correctedAt' => self::at('-1 hour'), 'correctedBy' => ['id' => A::id('treasurer'), 'etag' => '"r885f775009e9e85f967e92fd940e1d00"', 'name' => 'Terry Treasurer']],
        ]);
    }

    public function test_the_card_lists_each_instructor_with_the_times_recorded_not_recorded_and_corrected(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsEventSubmitAttendance, PermissionKey::EventsEventAttendanceEdit, PermissionKey::EventsEventCheckInDelete, PermissionKey::EventsEventCheckInEdit, PermissionKey::EventsTimeEntryView, PermissionKey::EventsTimeEntryMineView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptPage([
            self::entry('ann', 'Ann Started', ['startedAt' => self::after('+2 minutes')]),
            self::entry('nell', 'Nell Never'),
            self::corrected(),
        ]);

        $page = $this->get(self::roster());

        self::assertAdminPage($page);
        $day = self::evening()->format('D j M');
        $page->assertSeeTextInOrder(['Class time', 'Meeting', 'Instructor', 'Scheduled', 'Started', 'Ended',
            $day, 'Ann Started', '6:00 pm to 8:00 pm', '6:02 pm', 'Not recorded',
            $day, 'Nell Never', '6:00 pm to 8:00 pm', 'Not recorded', 'Not recorded',
            $day, 'Cara Corrected', 'Corrected', '6:00 pm to 8:00 pm', '6:04 pm', '8:10 pm']);
        $page->assertSee('data-testid="classTimeCorrected"', false);
        $page->assertDontSeeText('the button was pressed late');
        self::assertControlDisabled($page, 'editClassTime');
        $page->assertDontSee('/timeEntries/', false);
        $page->assertSeeTextInOrder(['Submit attendance and end class', 'Submit attendance and end class?', 'Submit attendance and end class']);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/timeEntries'));
    }

    public function test_the_card_drawn_without_the_permission_to_correct_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut(self::roster(), [PermissionKey::EventsEventRosterView, PermissionKey::EventsTimeEntryView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView], function (): void {
            $this->scriptPage([self::corrected(), self::entry('nell', 'Nell Never')]);
            $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/signatureRequests', 200, A::list([]));
        });
    }

    public function test_no_card_is_drawn_where_the_list_gives_no_entry_and_submit_reads_submit_attendance(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsEventSubmitAttendance, PermissionKey::EventsEventAttendanceEdit, PermissionKey::EventsEventCheckInDelete, PermissionKey::EventsEventCheckInEdit, PermissionKey::EventsTimeEntryView, PermissionKey::EventsTimeEntryMineView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptPage([]);

        $this->get(self::roster())->assertOk()->assertDontSee('data-testid="classTime"', false)
            ->assertSee('data-testid="submitAttendance"', false)->assertSeeTextInOrder(['Submit attendance', 'Submit attendance?'])->assertDontSeeText('end class');
    }

    public function test_no_submit_is_drawn_before_the_last_meeting_has_started(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsEventSubmitAttendance, PermissionKey::EventsEventAttendanceEdit, PermissionKey::EventsEventCheckInDelete, PermissionKey::EventsEventCheckInEdit, PermissionKey::EventsTimeEntryView, PermissionKey::EventsTimeEntryMineView, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptPage([self::entry('ann', 'Ann Started', ['startedAt' => self::after('+2 minutes')])], false);

        $this->get(self::roster())->assertOk()->assertSee('data-testid="classTime"', false)
            ->assertDontSee('data-testid="submitAttendance"', false)->assertDontSeeText('Submit attendance');
    }

    public function test_no_card_is_drawn_for_an_admin_who_may_not_read_the_times(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsEventSubmitAttendance, PermissionKey::EventsEventAttendanceEdit, PermissionKey::EventsEventCheckInDelete, PermissionKey::EventsEventCheckInEdit, PermissionKey::MoneyTimeEntryCorrect, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptPage(null);

        $this->get(self::roster())->assertOk()->assertDontSee('data-testid="classTime"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/timeEntries'));
    }

    public function test_edit_is_drawn_for_an_admin_who_may_correct_and_opens_the_form_filled(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsTimeEntryView, PermissionKey::EventsTimeEntryMineView, PermissionKey::MoneyTimeEntryCorrect, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptPage([self::corrected(), self::entry('nell', 'Nell Never')]);

        $this->get(self::roster())->assertOk()
            ->assertSee('href="'.self::form('cara').'" data-mh-modal="" data-mh-target="classTime" data-testid="editClassTime">Edit</a>', false)
            ->assertSee('href="'.self::form('nell').'" data-mh-modal="" data-mh-target="classTime" data-testid="editClassTime">Edit</a>', false);

        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/timeEntries', 200, A::list([self::corrected(), self::entry('nell', 'Nell Never')]));
        $form = $this->get(self::form('cara'));

        self::assertAdminPage($form);
        $this->assertSame(self::MEETING, $this->api->callsTo('GET', '/api/v1/events/'.self::EVENT.'/timeEntries')[1]['query']['meetingId'] ?? null);
        $form->assertSeeTextInOrder(['Correct class time', 'Meeting', self::evening()->format('D j M'), 'Instructor', 'Cara Corrected', 'Scheduled', '6:00 pm to 8:00 pm',
            'Corrected', 'Started on time; the button was pressed late.', 'Terry Treasurer, '.self::shown(self::at('-1 hour')), 'Started', 'Ended', 'Reason', 'Save']);
        $form->assertSee('name="startedAt" value="'.self::typed(self::after('+4 minutes +30 seconds')).'"', false);
        $form->assertSee('name="stoppedAt" value="'.self::typed(self::after('+2 hours +10 minutes +15 seconds')).'"', false);
        $form->assertSee('action="'.self::form('cara').'"', false);

        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/timeEntries', 200, A::list([self::entry('nell', 'Nell Never')]));
        $empty = $this->get(self::form('nell'))->assertOk();
        $empty->assertSee('name="startedAt" value=""', false)->assertSee('name="stoppedAt" value=""', false);
        $empty->assertDontSeeText('Started on time');
    }

    public function test_save_goes_through_the_reauthentication_sends_an_emptied_time_as_null_and_says_so_once(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsTimeEntryView, PermissionKey::EventsTimeEntryMineView, PermissionKey::MoneyTimeEntryCorrect, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $stopped = self::after('+2 hours +10 minutes +15 seconds');
        $input = [
            'startedAt' => '', 'startedAtShown' => (new \DateTimeImmutable(self::after('+4 minutes +30 seconds')))->format(DATE_ATOM),
            'stoppedAt' => self::typed($stopped), 'stoppedAtShown' => (new \DateTimeImmutable($stopped))->format(DATE_ATOM),
            'reason' => 'Start was pressed by mistake.', 'etag' => self::ROW_TAG,
        ];
        $path = '/api/v1/eventMeetings/'.self::MEETING.'/timeEntries/'.A::id('cara').'/correct';

        $form = parse_url(self::form('cara'), PHP_URL_PATH);
        $this->assertIsString($form);
        $this->sendThroughReauthentication('POST', $path, 200, self::entry('cara', 'Cara Corrected', ['stoppedAt' => $stopped]), $form, 'PUT', $form, $input, 'correctTimeEntry', ['meetingId' => self::MEETING, 'personId' => A::id('cara')])
            ->assertRedirect(self::roster());

        $this->assertSame(['startedAt' => null, 'stoppedAt' => $stopped, 'reason' => 'Start was pressed by mistake.'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->scriptPage([self::corrected()]);
        $this->get(self::roster())->assertOk()->assertSeeText('Class time corrected');
        $this->scriptPage([self::corrected()]);
        $this->get(self::roster())->assertOk()->assertDontSeeText('Class time corrected');
    }

    public function test_a_save_from_the_modal_redraws_the_card_in_place_and_says_so(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsTimeEntryView, PermissionKey::EventsTimeEntryMineView, PermissionKey::MoneyTimeEntryCorrect, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $stopped = self::after('+2 hours +10 minutes +15 seconds');
        $path = '/api/v1/eventMeetings/'.self::MEETING.'/timeEntries/'.A::id('cara').'/correct';
        $this->api->respond('POST', $path, 200, self::entry('cara', 'Cara Corrected', ['stoppedAt' => $stopped]));

        $this->call('PUT', self::form('cara'), ['etag' => self::ROW_TAG, 'stoppedAt' => self::typed($stopped), 'reason' => 'Pressed late.'], [], [], InPlace::fromModal(self::roster()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::roster());
        $this->scriptPage([self::corrected()]);
        $html = (string) $this->get(self::roster(), InPlace::read('classTime'))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="classTimeCorrected"', InPlace::part($html, 'classTime'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Class time corrected</div>', $html);
    }

    public function test_a_refusal_is_shown_on_the_form_by_its_field(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsTimeEntryView, PermissionKey::EventsTimeEntryMineView, PermissionKey::MoneyTimeEntryCorrect);
        $path = '/api/v1/eventMeetings/'.self::MEETING.'/timeEntries/'.A::id('cara').'/correct';
        $this->api->respond('POST', $path, 400, self::refused('invalidArgument', 'Nothing was changed: the end is before the start.', ['stoppedAt' => 'Give an end after the start.']));

        $answer = $this->from(self::form('cara'))->put(self::form('cara'), ['etag' => self::ROW_TAG, 'startedAt' => self::typed(self::after('+1 hour')), 'stoppedAt' => self::typed(self::after('+0 minutes')), 'reason' => 'Swapped.']);

        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/timeEntries', 200, A::list([self::corrected()]));
        $this->assertBackWithRefusal($answer, self::form('cara'), 'Nothing was changed: the end is before the start.', 'correctTimeEnded');
    }

    public function test_a_correction_sends_the_tag_of_the_entrys_row_and_a_change_made_since_is_drawn_on_its_form_with_the_entry_as_it_stands(): void
    {
        $this->holding(PermissionKey::EventsEventRosterView, PermissionKey::EventsEventRosterMineView, PermissionKey::EventsTimeEntryView, PermissionKey::EventsTimeEntryMineView, PermissionKey::MoneyTimeEntryCorrect);
        $path = '/api/v1/eventMeetings/'.self::MEETING.'/timeEntries/'.A::id('cara').'/correct';
        $drawn = self::entry('cara', 'Cara Corrected');
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/timeEntries', 200, A::list([$drawn]));
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/timeEntries', 200, A::list([[...self::corrected(), 'etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"']]));
        $this->api->respond('POST', $path, 412, self::refused('changedSinceRead', self::CHANGED_SINCE));

        $before = (string) $this->get(self::form('cara'))->assertOk()->getContent();
        $this->from(self::form('cara'))->put(self::form('cara'), ['etag' => $drawn['etag'], 'startedAt' => self::typed(self::after('+0 minutes')), 'stoppedAt' => self::typed(self::after('+2 hours')), 'reason' => 'Pressed late.'])
            ->assertRedirect(self::form('cara'));
        $after = (string) $this->get(self::form('cara'))->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('POST', $path)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $after);
        $this->assertStringContainsString($hidden, $after, 'The form keeps the tag it was sent with until the entry is opened again.');
        $this->assertStringContainsString('Started on time; the button was pressed late.', $after, 'The form is drawn from the entry as it stands.');
    }
}
