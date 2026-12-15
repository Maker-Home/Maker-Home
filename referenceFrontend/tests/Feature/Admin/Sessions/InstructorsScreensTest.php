<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\AddSessionInstructor;
use App\Http\Controllers\Admin\Sessions\ShowSession;
use App\Http\Middleware\RespondToModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Who teaches a session, on the admins' page of it (docs/design.md EVT-11, CERT-11): each instructor by name,
 * a link where the admin may see people, with Remove; for a class, Add from its program's instructors not
 * named yet, or a link to the program's page where none is left; for a session with no program, the page that
 * finds a person; no Add with eight named; the controls only for an admin who may manage the session, and
 * never on a canceled one; an instructor no longer certified to teach the program said so; and a refusal
 * shown at the card in the server's words.
 */
final class InstructorsScreensTest extends SessionsScreenTestCase
{
    /** The path of the session's instructors in the API. */
    private const string SET = '/api/v1/sessions/'.self::EVENT.'/instructors';

    /** The path of the program's instructors in the API. */
    private const string PROGRAM_LIST = '/api/v1/programs/'.self::PROGRAM.'/instructors';

    public function test_the_card_names_each_instructor_with_a_link_and_remove_and_offers_the_program_instructors_not_named(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView);
        $this->scriptEvent([self::named('avery', 'Avery Example')]);
        $this->scriptEvent([self::named('avery', 'Avery Example')]);
        $this->api->respond('GET', self::PROGRAM_LIST, 200, A::list([['etag' => '"r445ce4a572a9be669bc2395f20415663"', 'person' => A::personSummary('avery', 'Avery Example'), 'active' => true], ['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => false]]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $choose = $this->get('/admin/sessions/'.self::EVENT.'/instructors/choose')->assertOk();

        $page->assertSeeInOrder(['Date and time', 'Location', 'Who teaches it', 'Add instructor', 'Avery Example', '</form>', 'id="removeInstructorForm0"'], false);
        $page->assertSee('href="http://localhost/admin/sessions/'.self::EVENT.'/instructors/choose" data-mh-modal data-mh-target="'.ShowSession::INSTRUCTORS.'" data-testid="addInstructor">Add instructor</a>', false);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('avery').'"', false);
        $page->assertSee('action="http://localhost/admin/sessions/'.self::EVENT.'/instructors/'.A::id('avery').'"', false)->assertSee('data-testid="removeInstructor"', false);
        $this->assertStringNotContainsString('<select', InPlace::part((string) $page->getContent(), 'eventInstructors'));
        $page->assertDontSee('data-testid="noInstructors"', false);
        $this->assertCount(1, $this->api->callsTo('GET', self::PROGRAM_LIST), 'The session\'s page reads no program instructors; the form does.');
        $choose->assertSeeInOrder(['data-mh-modal-body', 'Add an instructor', 'Instructor', '<option value="'.A::id('blake').'"', 'Cancel', 'Add'], false);
        $choose->assertSee('name="'.AddSessionInstructor::FROM.'" value="'.AddSessionInstructor::FROM_CHOICE.'"', false)->assertDontSee('<option value="'.A::id('avery').'"', false);
    }

    public function test_an_instructor_no_longer_certified_to_teach_the_program_is_said_so_and_kept_with_nothing_disabled(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['instructorsNotCertified' => [A::id('blake')]], ['instructors' => [self::named('avery', 'Avery Example'), self::named('blake', 'Blake Example')]]));
        $this->api->respond('GET', self::PROGRAM_LIST, 200, A::list([]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSeeInOrder(['Avery Example', 'Blake Example', 'Not certified to teach this program now.']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="instructorNotCertified"'), 'Only the one not certified now is said so.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="removeInstructor"'), 'Both keep Remove, and nothing is disabled for it.');
    }

    public function test_a_class_with_nobody_named_says_so_and_with_no_program_instructor_left_links_to_the_program(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptEvent([]);

        $this->scriptEvent([]);
        $this->api->respond('GET', self::PROGRAM_LIST, 200, A::list([]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $choose = $this->get('/admin/sessions/'.self::EVENT.'/instructors/choose')->assertOk();

        $page->assertSee('No instructors yet')->assertSee('data-testid="addInstructor"', false);
        $choose->assertSee('href="http://localhost/admin/programs/'.self::PROGRAM.'" data-testid="programInstructors">Program instructors</a>', false)->assertDontSee('<select', false);
        $choose->assertSee('Every instructor of the program is on this class already.');
        $choose->assertSee('disabled title="Every instructor of the program is on this class already." data-testid="modalSave">Add<', false);
    }

    public function test_adding_from_the_choice_sends_the_whole_list_with_the_person_after_those_named(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptEvent([self::named('avery', 'Avery Example')]);
        $this->api->respond('PUT', self::SET, 200, self::managed([], ['instructors' => [self::named('avery', 'Avery Example'), self::named('blake', 'Blake Example')]]));

        $this->post('/admin/sessions/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddSessionInstructor::PERSON => A::id('blake')])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->assertSame(['personIds' => [A::id('avery'), A::id('blake')]], $this->api->callsTo('PUT', self::SET)[0]['body']);
        $this->get('/admin/sessions/'.self::EVENT)->assertDontSee('data-testid="done"', false);
    }

    public function test_a_session_of_an_event_program_finds_a_person_and_adds_the_one_chosen(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->scriptEvent([], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening']]);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('casey', 'Casey Example')]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $page->assertSee('href="http://localhost/admin/sessions/'.self::EVENT.'/instructors/new" data-mh-modal data-mh-target="'.ShowSession::INSTRUCTORS.'" data-testid="addInstructor">Add instructor</a>', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PROGRAM_LIST));

        $found = $this->get('/admin/sessions/'.self::EVENT.'/instructors/new?search=casey')->assertOk();
        $found->assertSee('Casey Example')->assertSee('name="'.AddSessionInstructor::PERSON.'" value="'.A::id('casey').'"', false);
        $this->assertSame('casey', $this->api->callsTo('GET', '/api/v1/people')[0]['query']['search']);

        $this->api->respond('PUT', self::SET, 200, self::managed([], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'instructors' => [self::named('casey', 'Casey Example')]]));
        $this->post('/admin/sessions/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddSessionInstructor::PERSON => A::id('casey')])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $this->assertSame(['personIds' => [A::id('casey')]], $this->api->callsTo('PUT', self::SET)[0]['body']);
    }

    public function test_add_an_instructor_opens_its_search_in_a_modal_whose_add_redraws_the_instructors(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $page = 'http://localhost/admin/sessions/'.self::EVENT;
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('casey', 'Casey Example')]));
        $this->scriptEvent([], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening']]);
        $this->api->respond('PUT', self::SET, 200, self::managed([], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening'], 'instructors' => [self::named('casey', 'Casey Example')]]));
        $this->scriptEvent([self::named('casey', 'Casey Example')], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening']]);

        $search = $this->get('/admin/sessions/'.self::EVENT.'/instructors/new?search=casey', InPlace::fromModal($page))->assertOk();
        $this->call('POST', $page.'/instructors', ['etag' => self::EVENT_TAG, AddSessionInstructor::PERSON => A::id('casey')], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowSession::INSTRUCTORS))->assertOk()->getContent();

        $search->assertSee('data-mh-modal-body data-mh-modal-stays', false)->assertSee('data-mh-modal-close>Cancel</a>', false);
        $this->assertStringContainsString('Casey Example', InPlace::part($html, 'eventInstructors'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_removing_sends_the_list_without_that_person(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptEvent([self::named('avery', 'Avery Example'), self::named('blake', 'Blake Example')]);
        $this->api->respond('PUT', self::SET, 200, self::managed([], ['instructors' => [self::named('blake', 'Blake Example')]]));

        $this->delete('/admin/sessions/'.self::EVENT.'/instructors/'.A::id('avery'), ['etag' => self::EVENT_TAG])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->assertSame(['personIds' => [A::id('blake')]], $this->api->callsTo('PUT', self::SET)[0]['body']);
        $this->get('/admin/sessions/'.self::EVENT)->assertDontSee('data-testid="done"', false);
    }

    public function test_a_refusal_is_shown_at_the_card_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptEvent([]);
        $this->api->respond('PUT', self::SET, 422, self::refused('notProgramInstructor', 'This person is not an instructor of the program.', ['personIds.0' => 'notProgramInstructor']));

        $this->post('/admin/sessions/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddSessionInstructor::PERSON => A::id('blake')])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->get('/admin/sessions/'.self::EVENT)->assertSeeInOrder(['Instructors', 'data-testid="instructorsRefused"', 'This person is not an instructor of the program.', 'No instructors yet'], false);
    }

    public function test_add_instructor_of_a_class_opens_its_form_in_a_modal_whose_save_redraws_the_card_and_whose_refusal_draws_the_form_again(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $page = 'http://localhost/admin/sessions/'.self::EVENT;
        $sent = ['etag' => self::EVENT_TAG, AddSessionInstructor::PERSON => A::id('blake'), AddSessionInstructor::FROM => AddSessionInstructor::FROM_CHOICE];
        $this->scriptEvent([]);
        $this->api->respond('PUT', self::SET, 422, self::refused('notProgramInstructor', 'This person is not an instructor of the program.', ['personIds.0' => 'notProgramInstructor']));
        $this->scriptEvent([]);
        $this->api->respond('GET', self::PROGRAM_LIST, 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        $this->scriptEvent([]);
        $this->api->respond('PUT', self::SET, 200, self::managed([], ['instructors' => [self::named('blake', 'Blake Example')]]));
        $this->scriptEvent([self::named('blake', 'Blake Example')]);

        $this->call('POST', $page.'/instructors', $sent, [], [], InPlace::fromModal($page))->assertRedirect($page.'/instructors/choose');
        $refused = (string) $this->get($page.'/instructors/choose')->assertOk()->getContent();
        $this->call('POST', $page.'/instructors', $sent, [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowSession::INSTRUCTORS))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*This person is not an instructor of the program\..*addInstructorChoice#s', $refused);
        $this->assertStringContainsString('Blake Example', InPlace::part($html, 'eventInstructors'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_with_eight_named_no_add_is_drawn(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptEvent(array_map(static fn (int $n): array => self::named('person'.$n, 'Person '.$n), range(1, 8)));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $this->assertSame(8, substr_count((string) $page->getContent(), 'data-testid="removeInstructor"'));
        $page->assertDontSee('data-testid="addInstructor"', false)->assertDontSee('Add instructor');
        $this->assertSame([], $this->api->callsTo('GET', self::PROGRAM_LIST));
    }

    public function test_a_canceled_event_shows_the_names_alone(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'canceled'], [
            'cancellation' => ['canceledAt' => self::at('-5 minutes'), 'reason' => 'Nobody can teach it.'],
            'instructors' => [self::named('avery', 'Avery Example')],
        ]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee('Avery Example')->assertDontSee('data-testid="removeInstructor"', false)->assertDontSee('Add instructor');
    }

    public function test_an_admin_who_may_not_manage_the_event_sees_the_names_with_remove_and_add_disabled(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptEvent([self::named('avery', 'Avery Example')]);

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee('Avery Example')->assertDontSee('admin/people/'.A::id('avery'), false);
        self::assertControlDisabled($page, 'removeInstructor');
        self::assertControlDisabled($page, 'addInstructor');
        $page->assertDontSee('/instructors/'.A::id('avery').'"', false);
        $this->assertStringNotContainsString('<select', InPlace::part((string) $page->getContent(), 'eventInstructors'));
        $this->assertSame([], $this->api->callsTo('GET', self::PROGRAM_LIST));
    }

    public function test_add_an_instructor_of_a_session_of_an_event_program_is_drawn_disabled_for_who_may_not_set_its_instructors(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::MembersPersonListView, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptEvent([], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening']]);

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        self::assertControlDisabled($page, 'addInstructor');
        $page->assertDontSee('/instructors/new', false);
    }

    public function test_the_card_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        foreach ([[], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening']]] as $session) {
            $this->assertControlsDisabledNotLeftOut('/admin/sessions/'.self::EVENT, [PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsRosterView, PermissionKey::EventsSessionWaitlistEntryView], function () use ($session): void {
                $this->scriptEvent([self::named('avery', 'Avery Example')], $session);
                $this->api->fallback('GET', self::PROGRAM_LIST, 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
                foreach (['registrations', 'purchases', 'waitlistEntries'] as $list) {
                    $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/'.$list, 200, A::list([]));
                }
            });
        }
    }

    /**
     * Script the session's page, a draft class by default, naming these instructors.
     *
     * @param  list<array{id: string, name: string}>  $instructors  Who it names.
     * @param  array<string, mixed>  $session  Fields of its calendar part to put in place of the defaults.
     */
    private function scriptEvent(array $instructors, array $session = []): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed([], ['instructors' => $instructors, ...$session]));
    }

    /**
     * An instructor as a session answers them.
     *
     * @param  string  $word  The word their id is made from.
     * @param  string  $name  Their name.
     * @return array{id: string, name: string, photoUrl: ?string}
     */
    private static function named(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r363688254b4f664cf5d99ce2caf9489d"', 'name' => $name, 'photoUrl' => null];
    }
}
