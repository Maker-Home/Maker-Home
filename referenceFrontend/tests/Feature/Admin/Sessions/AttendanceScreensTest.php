<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Sessions\RosterActions;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;
use Tests\Support\RosterAnswers;

/**
 * Taking a session's attendance on the admin's side, with the client faked: the roster page, each mark's call and where
 * it comes back to, Submit attendance, the page after submission, the link and words on the session's page and none for
 * an admin who may not take attendance, and the guests and the ID check step with each state of the row and no guest
 * button once attendance is submitted (EVT-9, EVT-10).
 */
final class AttendanceScreensTest extends SessionsScreenTestCase
{
    /**
     * The session as the admins' read of it answers it to an admin who may read its roster.
     *
     * @param  bool  $mayTake  Whether the server lets the admin take its attendance, and submit it.
     * @param  ?string  $submittedAt  When its attendance was submitted; null where it is not submitted.
     * @param  array<string, mixed>  $fields  Fields of its calendar part in place of the defaults.
     * @param  string  $state  The session's state.
     * @return array<string, mixed>
     */
    private static function readable(bool $mayTake = true, ?string $submittedAt = null, array $fields = [], string $state = 'published'): array
    {
        $session = self::calendarEvent(['registeredCount' => 3, 'checkedInCount' => 1, 'noShowCount' => 0, ...$fields]);
        if ($submittedAt !== null) {
            $session['attendanceSubmittedAt'] = $submittedAt;
        }
        $published = $state === 'draft' ? [] : ['publishedAt' => self::at('-1 day')];

        return [...self::managed(['state' => $state, 'mayTakeAttendance' => $mayTake, 'maySubmitAttendance' => $mayTake, ...$published]), ...$session, 'etag' => '"r0f3ef050410dfa39c79d6422368712f9"'];
    }

    /**
     * A registration as the roster lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  The person's name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function registrant(string $word, string $name, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rd8274e06c269d93839acb3d9ed584bbd"', 'person' => ['id' => A::id($word.'P'), 'etag' => '"rddbe1f051453a4cfa81fcca4d1d834d9"', 'name' => $name], 'state' => 'confirmed', 'toSign' => [], 'createdAt' => A::MOMENT,
            'guestCount' => 0, 'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkIn' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false, ...$fields,
        ];
    }

    /**
     * A check-in as the roster lists it.
     *
     * @param  string  $registrationWord  Its registration's word.
     * @param  string  $name  The person's name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function checkIn(string $registrationWord, string $name, array $fields = []): array
    {
        $at = self::at('-10 minutes');

        return [
            'id' => A::id($registrationWord.'C'),
            'etag' => '"r3c6a5f37917fbe10b51945428b92a9ee"', 'registrationId' => A::id($registrationWord), 'person' => ['id' => A::id($registrationWord.'P'), 'etag' => '"rd2f40e3af3783b61e10ef7cb101a37bf"', 'name' => $name],
            'guestCount' => 0, 'guestsPresent' => 0, 'arrivedAt' => $at, 'checkedInAt' => $at, 'toSign' => [], 'late' => false, 'leftEarly' => false, 'credentialType' => null, ...$fields,
        ];
    }

    /**
     * Script the roster: the session, and its registrations, each with its check-in.
     *
     * @param  array<string, mixed>  $session  The session, as readSession answers it.
     * @param  list<array<string, mixed>>  $registrants  Its registrations.
     * @param  list<array<string, mixed>>  $checkIns  Its check-ins.
     */
    private function scriptRoster(array $session, array $registrants, array $checkIns = []): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list(RosterAnswers::withCheckIns($registrants, $checkIns)));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/signatureRequests', 200, A::list([]));
    }

    /**
     * Script the session's admin page, with these registrations.
     *
     * @param  list<array<string, mixed>>  $registrants  Its registrations.
     * @param  ?array<string, mixed>  $session  The session as readSession answers it; null for one with no attendance facts.
     */
    private function scriptPage(array $registrants, ?array $session = null): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session ?? self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list($registrants));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/purchases', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
    }

    /**
     * The roster's address.
     */
    private static function roster(): string
    {
        return 'http://localhost/admin/sessions/'.self::EVENT.'/attendance';
    }

    /**
     * The address of one person's forms on the roster.
     *
     * @param  string  $registrationWord  The registration's word.
     */
    private static function person(string $registrationWord): string
    {
        return self::roster().'/registrations/'.A::id($registrationWord);
    }

    public function test_an_admin_who_may_take_attendance_sees_the_facts_and_the_roster_with_its_controls(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(true, null, self::started()), [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'photoUrl' => ContractAnswers::PHOTO_URL]),
            self::registrant('bob', 'Bob Absent', ['noShow' => true]),
            self::registrant('held', 'Held Unpaid', ['state' => 'awaitingPayment']),
        ], [self::checkIn('amy', 'Amy Arrived', ['late' => true])]);

        $page = $this->get('/admin/sessions/'.self::EVENT.'/attendance');

        self::assertAdminPage($page);
        $page->assertSee('href="http://localhost/admin/sessions/'.self::EVENT.'"', false);
        $page->assertSeeTextInOrder(['Safety class one', 'When', 'Where', 'Area one', 'Registered', '3', 'Checked in', '1']);
        $page->assertSeeTextInOrder(['Amy Arrived', 'Late', 'Mark completed', 'Bob Absent', 'No-show', 'Check in']);
        $page->assertSee('href="'.self::person('amy').'" data-mh-modal data-mh-tour-target="rowMore" data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowMore"', false)->assertSee('href="'.self::person('bob').'" data-mh-modal data-mh-tour-target="rowMore" data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowMore"', false);
        $page->assertDontSeeText('Held Unpaid');
        $page->assertSee('src="/photos/people/Ph0to001/photo?v=0123456789abcdef"', false);
        $page->assertSee('action="'.self::person('bob').'/check-in"', false);
        $page->assertSeeTextInOrder(['Submit attendance', '1 checked in, 0 completed, 1 did not come.']);
        $page->assertDontSee('data-testid="attendanceSubmitted"', false);
        $page->assertDontSee('data-testid="submitPaying"', false);
    }

    public function test_a_tap_on_a_roster_photo_opens_it_large_titled_with_the_name_and_a_person_without_a_photo_has_no_such_page(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(true, null, self::started()), [
            self::registrant('amy', 'Amy Arrived', ['photoUrl' => ContractAnswers::PHOTO_URL]),
            self::registrant('bob', 'Bob Absent'),
        ]);

        $roster = $this->get(self::roster())->assertOk();
        $roster->assertSee('href="'.self::person('amy').'/photo" data-mh-modal data-mh-page aria-label="Photo of Amy Arrived"', false)->assertDontSee(self::person('bob').'/photo', false);

        $photo = $this->get(self::person('amy').'/photo')->assertOk();
        self::assertAdminPage($photo);
        $photo->assertSee('data-mh-modal-body', false)->assertSeeTextInOrder(['Amy Arrived', 'Close']);
        $photo->assertSee('<img class="mh-roster-photo" src="/photos/people/Ph0to001/photo?v=0123456789abcdef" alt="Photo of Amy Arrived"', false)->assertSee('href="'.self::roster().'" data-mh-modal-close', false);

        $this->get(self::person('bob').'/photo')->assertNotFound();
        $this->get(self::person('noSuchPerson').'/photo')->assertNotFound();
    }

    public function test_the_box_that_confirms_submit_attendance_says_where_a_walk_in_is_still_paying(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(true, null, self::started()), [self::registrant('amy', 'Amy Arrived')]);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/walkInCodes', 200, A::list([[
            'id' => A::id('code'),
            'etag' => '"rc2c27e4185254871332ad297ae966443"', 'sessionId' => self::EVENT, 'createdAt' => self::at('-5 minutes'), 'expiresAt' => self::at('+5 minutes'),
            'status' => 'paying', 'createdBy' => ['id' => A::id('teacher'), 'etag' => '"r2ea2b63e1b9554f932f178219081e52d"', 'name' => 'Terry Teacher'],
        ]]));

        $page = $this->get('/admin/sessions/'.self::EVENT.'/attendance');

        self::assertAdminPage($page);
        $page->assertSee('<span data-testid="submitPaying">A person is still paying. They won&#039;t be on this roster if you submit now.</span>', false);
        $page->assertSeeTextInOrder(['Submit attendance', '0 checked in, 0 completed, 1 did not come.', 'A person is still paying.']);
    }

    public function test_each_mark_calls_its_one_operation_and_comes_back_to_the_roster(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit);
        $registrant = self::registrant('amy', 'Amy Arrived');
        $checkIn = self::checkIn('amy', 'Amy Arrived');
        $marks = [
            ['POST', self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)], 'POST', '/api/v1/sessions/'.self::EVENT.'/checkIns', 201, $checkIn, ['registrationId' => A::id('amy')]],
            ['PATCH', self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => self::ROW_TAG, 'late' => '1'], 'PATCH', '/api/v1/checkIns/'.A::id('amyC'), 200, $checkIn, ['late' => true]],
            ['DELETE', self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => self::ROW_TAG], 'DELETE', '/api/v1/checkIns/'.A::id('amyC'), 204, null, null],
            ['PUT', self::person('amy').'/no-show', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], 'PUT', '/api/v1/registrations/'.A::id('amy').'/noShow', 200, $registrant, null],
            ['DELETE', self::person('amy').'/no-show', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], 'DELETE', '/api/v1/registrations/'.A::id('amy').'/noShow', 200, $registrant, null],
            ['PUT', self::person('amy').'/completion', ['etag' => ''], 'PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 200, $registrant, ['status' => 'completed']],
            ['DELETE', self::person('amy').'/completion', ['etag' => ''], 'DELETE', '/api/v1/registrations/'.A::id('amy').'/completion', 200, $registrant, null],
        ];
        foreach ($marks as [$method, $address, $input, $apiMethod, $apiPath, $status, $answer, $body]) {
            $this->api->respond($apiMethod, $apiPath, $status, $answer);

            $this->from(self::roster())->call($method, $address, $input)->assertRedirect(self::roster());

            $calls = $this->api->callsTo($apiMethod, $apiPath);
            $this->assertSame($body, $calls[count($calls) - 1]['body'], $method.' '.$address);
        }
        foreach (['PUT', 'DELETE'] as $method) {
            $this->assertSame('"r0a0b0c0d0e0f00112233445566778899"', $this->api->callsTo($method, '/api/v1/registrations/'.A::id('amy').'/noShow')[0]['headers']['If-Match'] ?? null, $method.' no-show sends the row\'s tag.');
        }
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/checkIns')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_check_in_on_the_admins_roster_acts_in_place_by_the_rosters_parts(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->fallback('POST', '/api/v1/sessions/'.self::EVENT.'/checkIns', 201, self::checkIn('amy', 'Amy Arrived'));
        $this->scriptRoster(self::readable(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']), self::registrant('bob', 'Bob Absent')], [self::checkIn('amy', 'Amy Arrived')]);

        $this->call('POST', self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowTeachingCard::ROSTER, self::roster()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::roster());
        $html = (string) $this->get(self::roster(), InPlace::read(ShowTeachingCard::ROSTER))->assertOk()->getContent();

        $roster = InPlace::part($html, 'cardRoster');
        $this->assertMatchesRegularExpression('#id="rosterRow-'.A::id('amy').'"#', $roster);
        $this->assertStringContainsString('data-mh-target="'.ShowTeachingCard::ROSTER.'"', $roster, 'The rows and More name the same parts here as on the card.');
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_submit_attendance_calls_the_operation_and_comes_back_to_the_roster_saying_so(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/submitAttendance', 200, self::readable(true, self::at('-1 minute')));

        $this->post(self::roster().'/attendance-submission', ['etag' => self::EVENT_TAG, 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::roster())
            ->assertSessionHas(AdminFeedback::DONE, RosterActions::SUBMITTED);

        $this->assertSame(str_repeat('b', 32), $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/submitAttendance')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_once_submitted_an_admin_who_manages_events_keeps_the_controls_and_no_submit_is_offered(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $submitted = self::at('-1 hour');
        $this->scriptRoster(self::readable(true, $submitted), [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get(self::roster())->assertOk();

        $page->assertSee('data-testid="attendanceSubmitted"', false)->assertSeeText('Attendance submitted')->assertSeeText(self::shown($submitted));
        $page->assertSee('action="'.self::person('amy').'/check-in"', false);
        $page->assertDontSee('data-testid="submitAttendance"', false);
    }

    public function test_once_submitted_an_admin_who_does_not_manage_events_sees_check_in_disabled_and_more(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(true, self::at('-1 hour')), [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get(self::roster())->assertOk();

        $page->assertSeeText('Attendance submitted')->assertSeeText('Amy Arrived');
        $page->assertDontSee('action="'.self::person('amy').'/check-in"', false)->assertSee('data-testid="rosterRowMore"', false);
        self::assertControlDisabled($page, 'rosterRowCheckIn');
        $page->assertDontSee('data-testid="submitAttendance"', false);
    }

    public function test_an_admin_the_server_does_not_let_take_attendance_sees_each_rows_check_in_disabled_and_its_more(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(false), [self::registrant('amy', 'Amy Arrived'), self::registrant('bob', 'Bob Booked')]);

        $page = $this->get(self::roster())->assertOk();

        self::assertControlDisabled($page, 'rosterRowCheckIn');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="rosterRowCheckIn"'), 'Each row draws its Check in.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="rosterRowMore"'), 'Each row draws its More.');
        $page->assertDontSee('action="'.self::person('amy').'/check-in"', false);
    }

    public function test_before_submission_the_classs_instructor_who_does_not_manage_events_is_offered_the_marks(): void
    {
        $this->holding(PermissionKey::EventsSessionView);
        $instructor = ['id' => $this->personId, 'etag' => self::SAMPLE_TAG, 'name' => self::ACCOUNT_NAME, 'photoUrl' => null];
        $this->scriptRoster(self::readable(true, null, ['instructors' => [$instructor]]), [self::registrant('amy', 'Amy Arrived')]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/timeEntries', 200, A::list([]));

        $this->get(self::roster())->assertOk()->assertSee('action="'.self::person('amy').'/check-in"', false)->assertSee('data-testid="rosterRowMore"', false);
    }

    public function test_once_submitted_the_classs_instructor_who_does_not_manage_events_sees_the_marks_and_the_sheet_disabled(): void
    {
        $this->holding(PermissionKey::EventsSessionView);
        $instructor = ['id' => $this->personId, 'etag' => self::SAMPLE_TAG, 'name' => self::ACCOUNT_NAME, 'photoUrl' => null];
        $script = fn (): null => $this->scriptRoster(self::readable(true, self::at('-1 hour'), ['instructors' => [$instructor]]), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])], [self::checkIn('amy', 'Amy Arrived')]);
        $script();
        $script();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/timeEntries', 200, A::list([]));

        $page = $this->get(self::roster())->assertOk();
        $sheet = $this->get(self::person('amy'))->assertOk();

        $page->assertSeeText('Attendance submitted')->assertSeeText('Amy Arrived');
        $page->assertDontSee('action="'.self::person('amy').'/', false)->assertSee('data-testid="rosterRowMore"', false);
        $sheet->assertSeeText('Amy Arrived')->assertDontSee('action="'.self::person('amy').'/', false)->assertSee('disabled title="'.NoPermission::WORDS.'"', false);
    }

    public function test_a_refused_mark_is_shown_in_its_row_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 409, A::refusal('attendanceSubmitted', 'This class\'s attendance is already submitted.'));

        $this->from(self::roster())->put(self::person('amy').'/completion', ['etag' => self::ROW_TAG])->assertRedirect(self::roster());

        $this->scriptRoster(self::readable(), [self::registrant('amy', 'Amy Arrived')]);
        $this->get(self::roster())->assertOk()->assertSee('data-testid="rosterRowRefused"', false)
            ->assertSeeTextInOrder(['Amy Arrived', 'This class\'s attendance is already submitted.']);
    }

    public function test_late_sends_the_tag_of_the_check_ins_row_and_a_change_made_since_is_drawn_on_the_sheet_with_the_check_in_as_it_stands(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $drawn = self::checkIn('amy', 'Amy Arrived');
        $registrants = [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])];
        $this->scriptRoster(self::readable(), $registrants, [$drawn]);
        $this->scriptRoster(self::readable(), $registrants, [[...self::checkIn('amy', 'Amy Arrived', ['late' => true]), 'etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"']]);
        $this->api->respond('PATCH', '/api/v1/checkIns/'.A::id('amyC'), 412, self::refused('changedSinceRead', self::CHANGED_SINCE));

        $before = (string) $this->get(self::person('amy'))->assertOk()->getContent();
        $this->from(self::person('amy'))->patch(self::person('amy').'/check-ins/'.A::id('amyC'), ['etag' => $drawn['etag'], 'late' => '1', 'fromSheet' => '1'])->assertRedirect(self::person('amy'));
        $after = (string) $this->get(self::person('amy'))->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('PATCH', '/api/v1/checkIns/'.A::id('amyC'))[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $after);
        $this->assertStringContainsString($hidden, $after, 'The sheet keeps the tag it was sent with until the roster is opened again.');
        $this->assertMatchesRegularExpression('#aria-pressed="true">.*?Late#s', $after, 'The sheet is drawn from the check-in as it stands.');
    }

    public function test_a_completion_refused_for_want_of_an_id_check_is_shown_in_its_row_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $words = 'You can\'t mark this person completed until their ID check is on record. An admin records it.';
        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 422, A::refusal('requirementsNotMet', $words));

        $this->from(self::roster())->put(self::person('amy').'/completion', ['etag' => self::ROW_TAG])->assertRedirect(self::roster());

        $this->scriptRoster(self::readable(), [self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended'])]);
        $this->get(self::roster())->assertOk()->assertSee('data-testid="rosterRowRefused"', false)->assertSeeTextInOrder(['Amy Arrived', $words]);
    }

    public function test_a_rows_check_in_keeps_the_key_it_sent_after_the_key_was_used_already_with_other_details_until_the_roster_is_opened_again(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/checkIns', 409, A::refusal('idempotencyKeyReused', 'That was already sent with different details.'));
        $sent = str_repeat('c', 32);

        $this->from(self::roster())->post(self::person('amy').'/check-in', ['idempotencyKey' => $sent])->assertRedirect(self::roster());

        $this->scriptRoster(self::readable(), [self::registrant('amy', 'Amy Arrived')]);
        $this->get(self::roster())->assertOk()->assertSee('That was already sent with different details.')->assertSee('value="'.$sent.'"', false);
        $this->scriptRoster(self::readable(), [self::registrant('amy', 'Amy Arrived')]);
        $this->get(self::roster())->assertOk()->assertDontSee('value="'.$sent.'"', false);
    }

    public function test_a_check_in_too_early_opens_the_confirm_box_whose_button_sends_it_again_confirmed(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $words = 'This class starts Friday, December 4 at 6:00 pm. Check in anyway?';
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/checkIns', 409, A::refusal('tooEarly', $words));

        $this->from(self::roster())->post(self::person('amy').'/check-in', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect(self::roster());

        $this->scriptRoster(self::readable(), [self::registrant('amy', 'Amy Arrived')]);
        $html = (string) $this->get(self::roster())->assertOk()->assertDontSee('data-testid="rosterRowRefused"', false)->getContent();
        $this->assertStringContainsString(e($words), $html);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="'.preg_quote(self::person('amy'), '#').'/check-in" data-mh-target="'.ShowTeachingCard::ROSTER.'" >.*?name="allowEarly" value="1".*?<button type="submit" class="btn btn-primary">Check in</button>#s', $html);
    }

    public function test_the_events_page_offers_take_attendance_and_says_when_it_was_submitted(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsSessionWaitlistEntryView, PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit);
        $submitted = self::at('-1 hour');
        $this->scriptPage([self::registrant('amy', 'Amy Arrived')], self::readable(true, $submitted));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee('href="http://localhost/admin/sessions/'.self::EVENT.'/attendance" data-mh-page data-testid="takeAttendance">Take attendance</a>', false);
        $page->assertSeeTextInOrder(['Who is registered', 'Attendance submitted', self::shown($submitted)]);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT), 'The session is read once.');
    }

    public function test_an_admin_the_server_does_not_let_take_attendance_is_drawn_the_link_disabled(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsSessionWaitlistEntryView, PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView);
        $this->scriptPage([self::registrant('amy', 'Amy Arrived')], self::readable(false));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk()->assertSeeText('Who is registered');

        self::assertControlDisabled($page, 'takeAttendance');
        $page->assertDontSee('/attendance"', false);
    }

    public function test_the_classs_instructor_without_the_permission_is_offered_submit_and_take_attendance_where_the_server_says_they_may(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(true, null, self::started()), [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get('/admin/sessions/'.self::EVENT.'/attendance')->assertOk();

        $page->assertSee('/attendance/attendance-submission', false);
        $this->assertStringNotContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="submitBox"', (string) $page->getContent());
    }

    public function test_an_admin_the_server_does_not_let_take_attendance_is_drawn_submit_disabled_and_nothing_more_is_read(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(false, null, self::started()), [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get('/admin/sessions/'.self::EVENT.'/attendance')->assertOk();

        self::assertControlDisabled($page, 'submitBox');
        $page->assertDontSee('/attendance/attendance-submission', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT.'/walkInCodes'));
    }

    public function test_the_roster_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/sessions/'.self::EVENT.'/attendance', [PermissionKey::EventsRosterView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView], function (): void {
            $this->scriptRoster(self::readable(true, null, self::started()), [
                self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']),
                self::registrant('bob', 'Bob Absent'),
            ], [self::checkIn('amy', 'Amy Arrived')]);
            $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/timeEntries', 200, A::list([]));
        });
    }

    public function test_the_list_of_registrations_says_checked_in_with_the_time_completed_and_no_show(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsRosterView, PermissionKey::EventsSessionWaitlistEntryView);
        $checkedIn = self::at('-1 hour');
        $this->scriptPage([
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'checkIn' => self::checkIn('amy', 'Amy Arrived', ['arrivedAt' => $checkedIn, 'checkedInAt' => $checkedIn]), 'completedAt' => A::MOMENT]),
            self::registrant('bob', 'Bob Absent', ['attendance' => 'noShow']),
        ]);
        $time = (new \DateTimeImmutable($checkedIn))->setTimezone(new \DateTimeZone(self::ZONE))->format('g:i A');

        $this->get('/admin/sessions/'.self::EVENT)->assertOk()
            ->assertSeeTextInOrder(['Amy Arrived', 'Registered', 'Checked in '.$time, 'Completed', 'Bob Absent', 'Registered', 'No-show']);
    }

    public function test_a_draft_has_its_attendance_page_from_the_admins_read(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(true, null, self::started(), 'draft'), [self::registrant('amy', 'Amy Arrived')]);

        $page = $this->get('/admin/sessions/'.self::EVENT.'/attendance');

        self::assertAdminPage($page);
        $page->assertSeeTextInOrder(['Safety class one', 'Registered', '3', 'Checked in', '1', 'Amy Arrived', 'Check in', 'Submit attendance']);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/sessions/'.self::EVENT));
    }

    public function test_an_event_granting_two_certifications_opens_the_form_on_the_admins_side(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $granted = [['id' => A::id('router'), 'etag' => '"r8158af1a2cd765c2ff8032213d297e49"', 'name' => 'CNC router'], ['id' => A::id('saw'), 'etag' => '"raf6036639819de6d8eefd4105faecac9"', 'name' => 'Track saw']];
        $session = self::readable(true, null, ['grantedCertifications' => $granted]);
        $amy = self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']);
        $this->scriptRoster($session, [$amy], [self::checkIn('amy', 'Amy Arrived')]);

        $this->get(self::roster())->assertOk()
            ->assertSee('href="'.self::person('amy').'/completion" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'">Mark completed', false);

        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list([$amy]));
        $form = $this->get(self::person('amy').'/completion');

        self::assertAdminPage($form);
        $form->assertSeeTextInOrder(['Mark completed', 'Amy Arrived', 'CNC router', 'Track saw', 'Mark completed']);
        $form->assertSee('action="'.self::person('amy').'/completion"', false);
        $form->assertSee('<input type="hidden" name="etag" value="'.e($amy['etag']).'">', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrations/'.A::id('amy')), 'The form carries the tag of the person\'s row of the roster, and no registration is read for it.');
    }

    public function test_the_admins_sheet_offers_did_not_complete_whose_form_sends_the_note(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $session = self::readable(true, null, ['grantedCertifications' => [['id' => A::id('router'), 'etag' => '"r8158af1a2cd765c2ff8032213d297e49"', 'name' => 'CNC router']]]);
        $amy = self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended']);
        $this->scriptRoster($session, [$amy], [self::checkIn('amy', 'Amy Arrived')]);

        $this->get(self::person('amy'))->assertOk()->assertSee('href="'.self::person('amy').'/did-not-complete"', false);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list([$amy]));
        $form = $this->get(self::person('amy').'/did-not-complete');
        self::assertAdminPage($form);
        $form->assertSeeTextInOrder(['Did not complete', 'Amy Arrived', 'Note for whoever teaches them next', 'Save'])->assertSee('<input type="hidden" name="etag" value="'.e($amy['etag']).'">', false);

        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('amy').'/completion', 200, ['etag' => '"r592d2149f714d41ee98d16aa86cd0a55"', ...$amy, 'notCompletedAt' => A::MOMENT, 'completionNote' => 'Needs the router part again.']);
        $this->from(self::person('amy').'/did-not-complete')->put(self::person('amy').'/did-not-complete', ['etag' => $amy['etag'], 'note' => 'Needs the router part again.'])->assertRedirect(self::roster());
        $this->assertSame(['status' => 'incomplete', 'note' => 'Needs the router part again.'], $this->api->callsTo('PUT', '/api/v1/registrations/'.A::id('amy').'/completion')[0]['body']);
    }

    public function test_a_person_who_arrived_and_waits_to_sign_is_shown_so_on_the_admins_roster(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptRoster(self::readable(), [self::registrant('zed', 'Zed Waiting', ['etag' => '"r8afd5d698b331956c412de9e59c85cb5"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])], [
            self::checkIn('zed', 'Zed Waiting', ['etag' => '"reca3c58f9743459a25c43e2c9323e53e"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
        ]);

        $this->scriptRoster(self::readable(), [self::registrant('zed', 'Zed Waiting', ['etag' => '"r8afd5d698b331956c412de9e59c85cb5"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])], [
            self::checkIn('zed', 'Zed Waiting', ['etag' => '"reca3c58f9743459a25c43e2c9323e53e"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]),
        ]);

        $page = $this->get(self::roster())->assertOk();

        $page->assertSeeTextInOrder(['Zed Waiting', 'Waiting for a signature: Liability agreement', 'Ask them to sign it on their phone.']);
        $page->assertDontSee('data-testid="rosterRowCheckIn"', false)->assertDontSeeText('Mark completed');
        $sheet = $this->get(self::person('zed'))->assertOk();
        self::assertAdminPage($sheet);
        $sheet->assertSeeTextInOrder(['Zed Waiting', 'Waiting for a signature: Liability agreement.', 'Undo'])->assertSee('action="'.self::person('zed').'/check-ins/'.A::id('zedC').'"', false);
    }

    public function test_the_admins_roster_names_the_classs_documents_and_offers_a_code_for_each_left_to_sign(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $rules = A::id('laserRules');
        $toSign = [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']], ['documentId' => $rules, 'title' => 'Laser safety rules', 'stillToSign' => ['person'], 'signers' => ['person']]];
        $waiting = ['etag' => '"r8afd5d698b331956c412de9e59c85cb5"', 'toSign' => $toSign];
        $this->scriptRoster(self::readable(fields: ['documents' => [['id' => $rules, 'etag' => '"r8ab6e22de199de1454acbc19e9905869"', 'title' => 'Laser safety rules', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null]]]), [self::registrant('zed', 'Zed Waiting', $waiting)], [
            self::checkIn('zed', 'Zed Waiting', ['checkedInAt' => null, ...$waiting]),
        ]);

        $html = (string) $this->get(self::roster())->assertOk()->getContent();

        $this->assertStringContainsString('<span data-testid="classDocuments">Documents: <a href="http://localhost/portal/documents/'.$rules.'" data-testid="classDocumentsLink">Laser safety rules</a></span>', $html);
        $this->assertStringContainsString('Waiting for a signature: Liability agreement and Laser safety rules</span>', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="rosterRowSigningCode"'));
        $this->assertStringContainsString('href="'.self::person('zed').'/signing-code?documentId='.$rules.'" data-mh-modal', $html);
        $this->assertStringContainsString('>Code: Laser safety rules<span class="visually-hidden"> for Zed Waiting</span></a>', $html);
    }

    public function test_an_admins_roster_offers_show_code_to_sign_which_opens_its_page_in_the_modal_and_email_the_link_on_the_sheet(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $waiting = static fn (): array => [[self::registrant('zed', 'Zed Waiting', ['etag' => '"r8afd5d698b331956c412de9e59c85cb5"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]], 'emailHint' => 'z•••@e•••.org'])], [self::checkIn('zed', 'Zed Waiting', ['etag' => '"reca3c58f9743459a25c43e2c9323e53e"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])]];
        $this->scriptRoster(self::readable(), ...$waiting());
        $made = '/api/v1/checkIns/'.A::id('zedC').'/signatureRequests';
        $at = self::person('zed').'/check-ins/'.A::id('zedC').'/signature-requests';
        $request = ['id' => A::id('code'), 'etag' => '"rc2c27e4185254871332ad297ae966443"', 'status' => 'open', 'expiresAt' => self::at('+10 minutes'), 'agreement' => null, 'place' => null, 'forName' => 'Zed Waiting', 'stillToSign' => ['person'], 'signers' => ['person'],
            'session' => ['id' => self::EVENT, 'etag' => '"r3ae85300dbe1d0344dc80149c42bcae6"', 'title' => 'Sample session', 'startsAt' => self::at('-1 hour'), 'toSign' => []], 'checkInId' => A::id('zedC'), 'delivery' => 'code',
            'createdBy' => null, 'createdAt' => self::at('now'), 'addressHint' => null, 'addressTyped' => false, 'signedAt' => null];
        $this->api->respond('POST', $made, 201, ['etag' => '"rc1d266b18a9fd59fa8a01fda225c06c6"', ...$request, 'secret' => 'AdminSecretAdminSecretAdminSecretAdminSec1']);

        $page = self::person('zed').'/signing-code?documentId='.A::id('liability');
        $roster = (string) $this->get(self::roster())->assertOk()->getContent();
        $this->assertStringContainsString('<a class="btn btn-primary" href="'.e($page).'" data-mh-modal data-mh-tour-target="signingCode" data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowSigningCode">Show code', $roster);
        $this->assertStringNotContainsString('id="signingPanel"', $roster, 'The roster draws no code.');
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/walkIn\.js\?v=\d+" defer></script>#', $roster, 'The roster loads the script its modal\'s page needs.');

        $this->scriptRoster(self::readable(), ...$waiting());
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/signatureRequests', 200, A::list([]));
        $code = $this->get($page, [RespondToModal::HEADER => '1'])->assertOk();
        self::assertAdminPage($code);
        $html = (string) $code->getContent();
        $this->assertSame(['delivery' => 'code', 'documentId' => A::id('liability')], $this->api->callsTo('POST', $made)[0]['body']);
        $this->assertStringContainsString('data-mh-modal-title="Code to sign for Zed Waiting"', $html);
        $this->assertStringContainsString('<span data-mh-walk-in-code="'.e('http://localhost/sign?request='.A::id('code').'&secret=AdminSecretAdminSecretAdminSecretAdminSec1').'"></span>', $html);
        $this->assertStringContainsString('<li>For Zed Waiting only. The code lasts 10 minutes.</li>', $html);
        $this->assertStringContainsString('<form method="post" action="'.self::roster().'/signing-code" id="signingClose">', $html);

        $this->api->respond('POST', $made, 201, ['etag' => '"rc1d266b18a9fd59fa8a01fda225c06c6"', ...$request, 'secret' => 'AdminSecretAdminSecretAdminSecretAdminSec2']);
        $this->post($at, ['delivery' => 'code', 'documentId' => A::id('liability'), 'idempotencyKey' => str_repeat('a', 32)])->assertStatus(303)->assertRedirect($page);
        $this->get(self::person('someoneElse').'/signing-code')->assertNotFound();

        $this->scriptRoster(self::readable(), ...$waiting());
        $sheet = $this->get(self::person('zed'))->assertOk();
        self::assertAdminPage($sheet);
        $sheet->assertSeeTextInOrder(['Zed Waiting', 'Sign', 'Show code', 'Email the link', 'Send to z•••@e•••.org', 'Or another email address', 'Send', 'Attendance', 'Undo arrival']);
        $sheet->assertSee('<form method="post" action="'.$at.'" class="mb-3" data-testid="rosterSheetEmailLink">', false);

        $this->delete(self::roster().'/signing-code')->assertStatus(303)->assertRedirect(self::roster());
    }

    public function test_an_admin_who_may_not_take_attendance_sees_show_code_to_sign_and_send_drawn_disabled(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $waiting = static fn (): array => [[self::registrant('zed', 'Zed Waiting', ['etag' => '"r8afd5d698b331956c412de9e59c85cb5"', 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])], [self::checkIn('zed', 'Zed Waiting', ['etag' => '"reca3c58f9743459a25c43e2c9323e53e"', 'checkedInAt' => null, 'toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]])]];
        $this->scriptRoster(self::readable(false), ...$waiting());

        $html = (string) $this->get(self::roster())->assertOk()->getContent();
        $this->assertStringContainsString('disabled title="You do not have permission for this." data-testid="rosterRowSigningCode">Show code', $html);
        $this->assertStringNotContainsString('class="mh-roster__form" data-testid="rosterRowSigningCode"', $html);

        $this->scriptRoster(self::readable(false), ...$waiting());
        $this->get(self::person('zed'))->assertOk()->assertSee('disabled title="You do not have permission for this." data-testid="rosterSheetEmailSend">Send', false);
    }

    /**
     * The roster with Amy checked in and one of her two guests here, and Bob not checked in with one guest,
     * at a session whose 3 registered bring 3 guests.
     *
     * @param  ?string  $submittedAt  When its attendance was submitted; null where it is not submitted.
     */
    private function scriptGuests(?string $submittedAt = null): void
    {
        $session = self::readable(true, $submittedAt, ['registeredGuestCount' => 3]);
        $session['guestsCheckedInCount'] = 1;
        $this->scriptRoster($session, [
            self::registrant('amy', 'Amy Arrived', ['attendance' => 'attended', 'guestCount' => 2]),
            self::registrant('bob', 'Bob Waiting', ['guestCount' => 1]),
        ], [self::checkIn('amy', 'Amy Arrived', ['guestCount' => 2, 'guestsPresent' => 1])]);
    }

    public function test_an_event_with_guests_draws_each_state_and_counts_the_guests_apart(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptGuests();
        $this->scriptGuests();
        $this->scriptGuests();

        $page = $this->get(self::roster())->assertOk();

        $page->assertSeeTextInOrder(['Registered', '3, and 3 guests', 'Checked in', '1, and 1 guest']);
        $page->assertSeeTextInOrder(['Amy Arrived', '1 of 2 guests here', 'Bob Waiting', 'with 1 guest']);
        $amy = $this->get(self::person('amy'))->assertOk();
        $amy->assertSeeTextInOrder(['Amy Arrived', 'Guests here: 1 of 2', 'Fewer', 'More', 'Late', 'Left early', 'Undo check-in']);
        $amy->assertSee('action="'.self::person('amy').'/check-ins/'.A::id('amyC').'" class="mh-roster__form" data-testid="rosterSheetGuestsFewer"', false)
            ->assertSee('action="'.self::person('amy').'/check-ins/'.A::id('amyC').'" class="mh-roster__form" data-testid="rosterSheetGuestsMore"', false);
    }

    public function test_the_admins_sheet_draws_no_check_id_and_no_photo_and_their_old_addresses_are_not_found(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::MembersIdentityCheckCreate, PermissionKey::MembersPrivatePhotoEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptGuests();
        $this->scriptGuests();
        $this->scriptGuests();

        $this->get(self::roster())->assertOk()->assertDontSee('data-mh-camera', false)->assertDontSee('/identityCheck', false)->assertDontSee('/private-photo', false);
        foreach (['amy', 'bob'] as $who) {
            $this->get(self::person($who))->assertOk()->assertDontSeeText('Check ID')->assertDontSeeText('Photo')
                ->assertDontSee('/identityCheck', false)->assertDontSee('/private-photo', false);
        }
        $before = count($this->api->callsBesideTheOrganization());
        $this->get(self::person('amy').'/identity-check')->assertNotFound();
        $this->get(self::person('amy').'/private-photo')->assertNotFound();
        // A form sent to an address no route has is answered as any such address is: not allowed.
        $this->post(self::person('amy').'/identity-check', ['documentType' => 'passport', 'idempotencyKey' => str_repeat('g', 32)])->assertStatus(405);
        $this->put(self::person('amy').'/private-photo', [])->assertStatus(405);
        $this->assertCount($before, $this->api->callsBesideTheOrganization(), 'The old addresses call nothing.');
    }

    public function test_once_submitted_an_admin_who_manages_events_is_offered_no_guest_button(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptGuests(self::at('-1 hour'));
        $this->scriptGuests(self::at('-1 hour'));

        $this->get(self::roster())->assertOk()->assertSeeText('Attendance submitted')->assertSeeText('1 of 2 guests here')->assertSee('data-testid="rosterRowMore"', false);
        $sheet = $this->get(self::person('amy'))->assertOk();
        $sheet->assertDontSee('name="guestsPresent"', false)->assertSeeText('Late');
        $sheet->assertSee('action="'.self::person('amy').'/check-ins/'.A::id('amyC').'"', false);
    }

    public function test_the_page_says_under_its_title_which_roster_type_its_instructors_use_where_it_is_not_the_standard_roster(): void
    {
        $this->holding(PermissionKey::EventsRosterView, PermissionKey::EventsRosterMineView, PermissionKey::EventsSessionSubmitAttendance, PermissionKey::EventsAttendanceEdit, PermissionKey::EventsCheckInDelete, PermissionKey::EventsCheckInEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $line = '<p class="mh-page-header__line">';

        $this->scriptRoster(self::readable(true, null, ['rosterType' => 'onboarding']), []);
        $this->get('/admin/sessions/'.self::EVENT.'/attendance')->assertOk()->assertSee($line.'Its instructors use Onboarding.</p>', false);

        $this->api->forgetResponses();
        $this->scriptRoster(self::readable(true, null, ['rosterType' => 'standard']), []);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(self::PROGRAM, 'Sample program'));
        $this->get('/admin/sessions/'.self::EVENT.'/attendance')->assertOk()->assertDontSee($line, false);

        $this->api->forgetResponses();
        $this->scriptRoster(self::readable(true, null, ['rosterType' => 'standard']), []);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"r6d8b1fcbcab5f63ae5e0e76bf8b6e7d3"', ...self::program(self::PROGRAM, 'Sample program'), 'rosterType' => 'woodshop', 'rosterTypeDeclared' => false]);
        $this->get('/admin/sessions/'.self::EVENT.'/attendance')->assertOk()
            ->assertSee($line.'Roster: woodshop. This roster type is not installed, so its classes use the standard roster.</p>', false);
    }
}
