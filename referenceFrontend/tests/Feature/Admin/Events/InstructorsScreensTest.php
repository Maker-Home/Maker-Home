<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\AddEventInstructor;
use App\Http\Controllers\Admin\Events\RemoveEventInstructor;
use App\Http\Controllers\Admin\Events\ShowEvent;
use App\Http\Middleware\AnswerModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Who teaches an event, on the admins' page of it (docs/design.md EVT-11, CERT-11): each instructor by name,
 * a link where the admin may see people, with Remove; for a class, Add from its course's instructors not
 * named yet, or a link to the course's page where none is left; for an event with no course, the page that
 * finds a person; no Add with eight named; the controls only for an admin who may manage the event, and
 * never on a canceled one; an instructor no longer certified to teach the course said so; and a refusal
 * shown at the card in the server's words.
 */
final class InstructorsScreensTest extends EventsScreenTestCase
{
    /** The path of the event's instructors in the API. */
    private const string SET = '/api/v1/events/'.self::EVENT.'/instructors';

    /** The path of the course's instructors in the API. */
    private const string COURSE_LIST = '/api/v1/courses/'.self::COURSE.'/instructors';

    public function test_the_card_names_each_instructor_with_a_link_and_remove_and_offers_the_course_instructors_not_named(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);
        $this->scriptEvent([self::named('avery', 'Avery Example')]);
        $this->scriptEvent([self::named('avery', 'Avery Example')]);
        $this->api->answer('GET', self::COURSE_LIST, 200, A::list([['etag' => '"r445ce4a572a9be669bc2395f20415663"', 'person' => A::personSummary('avery', 'Avery Example'), 'active' => true], ['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => false]]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $choose = $this->get('/admin/events/'.self::EVENT.'/instructors/choose')->assertOk();

        $page->assertSeeInOrder(['Date and time', 'Location', '</form>', 'People', 'Instructors', 'Add instructor', 'Avery Example'], false);
        $page->assertSee('href="http://localhost/admin/events/'.self::EVENT.'/instructors/choose" data-mh-modal data-mh-target="'.ShowEvent::INSTRUCTORS.'" data-testid="addInstructor">Add instructor</a>', false);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('avery').'"', false);
        $page->assertSee('action="http://localhost/admin/events/'.self::EVENT.'/instructors/'.A::id('avery').'"', false)->assertSee('data-testid="removeInstructor"', false);
        $this->assertStringNotContainsString('<select', InPlace::part((string) $page->getContent(), 'eventInstructors'));
        $page->assertDontSee('data-testid="noInstructors"', false);
        $this->assertCount(1, $this->api->callsTo('GET', self::COURSE_LIST), 'The event\'s page reads no course instructors; the form does.');
        $choose->assertSeeInOrder(['data-mh-modal-body', 'Add an instructor', 'Instructor', '<option value="'.A::id('blake').'"', 'Cancel', 'Add'], false);
        $choose->assertSee('name="'.AddEventInstructor::FROM.'" value="'.AddEventInstructor::FROM_CHOICE.'"', false)->assertDontSee('<option value="'.A::id('avery').'"', false);
    }

    public function test_an_instructor_no_longer_certified_to_teach_the_course_is_said_so_and_kept_with_nothing_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['instructorsNotCertified' => [A::id('blake')]], ['instructors' => [self::named('avery', 'Avery Example'), self::named('blake', 'Blake Example')]]));
        $this->api->answer('GET', self::COURSE_LIST, 200, A::list([]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSeeInOrder(['Avery Example', 'Blake Example', 'Not certified to teach this course now.']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="instructorNotCertified"'), 'Only the one not certified now is said so.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="removeInstructor"'), 'Both keep Remove, and nothing is disabled for it.');
    }

    public function test_a_class_with_nobody_named_says_so_and_with_no_course_instructor_left_links_to_the_course(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptEvent([]);

        $this->scriptEvent([]);
        $this->api->answer('GET', self::COURSE_LIST, 200, A::list([]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $choose = $this->get('/admin/events/'.self::EVENT.'/instructors/choose')->assertOk();

        $page->assertSee('No instructors yet')->assertSee('data-testid="addInstructor"', false);
        $choose->assertSee('href="http://localhost/admin/courses/'.self::COURSE.'" data-testid="courseInstructors">Course instructors</a>', false)->assertDontSee('<select', false);
        $choose->assertSee('Every instructor of the course is on this class already.');
        $choose->assertSee('disabled title="Every instructor of the course is on this class already." data-testid="modalSave">Add<', false);
    }

    public function test_adding_from_the_choice_sends_the_whole_list_with_the_person_after_those_named(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptEvent([self::named('avery', 'Avery Example')]);
        $this->api->answer('PUT', self::SET, 200, self::managed([], ['instructors' => [self::named('avery', 'Avery Example'), self::named('blake', 'Blake Example')]]));

        $this->post('/admin/events/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddEventInstructor::PERSON => A::id('blake')])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertSame(['personIds' => [A::id('avery'), A::id('blake')]], $this->api->callsTo('PUT', self::SET)[0]['body']);
        $this->get('/admin/events/'.self::EVENT)->assertSee(AddEventInstructor::DONE);
    }

    public function test_an_event_with_no_course_finds_a_person_and_adds_the_one_chosen(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->scriptEvent([], ['type' => 'generalEvent', 'course' => null]);
        $this->api->answer('GET', '/api/v1/people', 200, A::list([A::person('casey', 'Casey Example')]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $page->assertSee('href="http://localhost/admin/events/'.self::EVENT.'/instructors/new" data-mh-modal data-mh-target="'.ShowEvent::INSTRUCTORS.'" data-testid="addInstructor">Add instructor</a>', false);
        $this->assertSame([], $this->api->callsTo('GET', self::COURSE_LIST));

        $found = $this->get('/admin/events/'.self::EVENT.'/instructors/new?find=casey')->assertOk();
        $found->assertSee('Casey Example')->assertSee('name="'.AddEventInstructor::PERSON.'" value="'.A::id('casey').'"', false);
        $this->assertSame('casey', $this->api->callsTo('GET', '/api/v1/people')[0]['query']['search']);

        $this->api->answer('PUT', self::SET, 200, self::managed([], ['type' => 'generalEvent', 'course' => null, 'instructors' => [self::named('casey', 'Casey Example')]]));
        $this->post('/admin/events/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddEventInstructor::PERSON => A::id('casey')])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $this->assertSame(['personIds' => [A::id('casey')]], $this->api->callsTo('PUT', self::SET)[0]['body']);
    }

    public function test_add_an_instructor_opens_its_search_in_a_modal_whose_add_redraws_the_instructors(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $page = 'http://localhost/admin/events/'.self::EVENT;
        $this->api->answer('GET', '/api/v1/people', 200, A::list([A::person('casey', 'Casey Example')]));
        $this->scriptEvent([], ['type' => 'generalEvent', 'course' => null]);
        $this->api->answer('PUT', self::SET, 200, self::managed([], ['type' => 'generalEvent', 'course' => null, 'instructors' => [self::named('casey', 'Casey Example')]]));
        $this->scriptEvent([self::named('casey', 'Casey Example')], ['type' => 'generalEvent', 'course' => null]);

        $search = $this->get('/admin/events/'.self::EVENT.'/instructors/new?find=casey', InPlace::fromModal($page))->assertOk();
        $this->call('POST', $page.'/instructors', ['etag' => self::EVENT_TAG, AddEventInstructor::PERSON => A::id('casey')], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowEvent::INSTRUCTORS))->assertOk()->getContent();

        $search->assertSee('data-mh-modal-body data-mh-modal-stays', false)->assertSee('data-mh-modal-close>Cancel</a>', false);
        $this->assertStringContainsString('Casey Example', InPlace::part($html, 'eventInstructors'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.AddEventInstructor::DONE.'</div>', $html);
    }

    public function test_removing_sends_the_list_without_that_person(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptEvent([self::named('avery', 'Avery Example'), self::named('blake', 'Blake Example')]);
        $this->api->answer('PUT', self::SET, 200, self::managed([], ['instructors' => [self::named('blake', 'Blake Example')]]));

        $this->delete('/admin/events/'.self::EVENT.'/instructors/'.A::id('avery'), ['etag' => self::EVENT_TAG])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertSame(['personIds' => [A::id('blake')]], $this->api->callsTo('PUT', self::SET)[0]['body']);
        $this->get('/admin/events/'.self::EVENT)->assertSee(RemoveEventInstructor::DONE);
    }

    public function test_a_refusal_is_shown_at_the_card_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptEvent([]);
        $this->api->answer('PUT', self::SET, 422, self::refused('notCourseInstructor', 'This person is not an instructor of the course.', ['personIds.0' => 'notCourseInstructor']));

        $this->post('/admin/events/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddEventInstructor::PERSON => A::id('blake')])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->get('/admin/events/'.self::EVENT)->assertSeeInOrder(['Instructors', 'data-testid="instructorsRefused"', 'This person is not an instructor of the course.', 'No instructors yet'], false);
    }

    public function test_add_instructor_of_a_class_opens_its_form_in_a_modal_whose_save_redraws_the_card_and_whose_refusal_draws_the_form_again(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $page = 'http://localhost/admin/events/'.self::EVENT;
        $sent = ['etag' => self::EVENT_TAG, AddEventInstructor::PERSON => A::id('blake'), AddEventInstructor::FROM => AddEventInstructor::FROM_CHOICE];
        $this->scriptEvent([]);
        $this->api->answer('PUT', self::SET, 422, self::refused('notCourseInstructor', 'This person is not an instructor of the course.', ['personIds.0' => 'notCourseInstructor']));
        $this->scriptEvent([]);
        $this->api->answer('GET', self::COURSE_LIST, 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        $this->scriptEvent([]);
        $this->api->answer('PUT', self::SET, 200, self::managed([], ['instructors' => [self::named('blake', 'Blake Example')]]));
        $this->scriptEvent([self::named('blake', 'Blake Example')]);

        $this->call('POST', $page.'/instructors', $sent, [], [], InPlace::fromModal($page))->assertRedirect($page.'/instructors/choose');
        $refused = (string) $this->get($page.'/instructors/choose')->assertOk()->getContent();
        $this->call('POST', $page.'/instructors', $sent, [], [], InPlace::fromModal($page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowEvent::INSTRUCTORS))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*This person is not an instructor of the course\..*addInstructorChoice#s', $refused);
        $this->assertStringContainsString('Blake Example', InPlace::part($html, 'eventInstructors'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.AddEventInstructor::DONE.'</div>', $html);
    }

    public function test_with_eight_named_no_add_is_drawn(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptEvent(array_map(static fn (int $n): array => self::named('person'.$n, 'Person '.$n), range(1, 8)));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $this->assertSame(8, substr_count((string) $page->getContent(), 'data-testid="removeInstructor"'));
        $page->assertDontSee('data-testid="addInstructor"', false)->assertDontSee('Add instructor');
        $this->assertSame([], $this->api->callsTo('GET', self::COURSE_LIST));
    }

    public function test_a_canceled_event_shows_the_names_alone(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed(['state' => 'canceled'], [
            'cancellation' => ['canceledAt' => self::at('-5 minutes'), 'reason' => 'Nobody can teach it.'],
            'instructors' => [self::named('avery', 'Avery Example')],
        ]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('Avery Example')->assertDontSee('data-testid="removeInstructor"', false)->assertDontSee('Add instructor');
    }

    public function test_an_admin_who_may_not_manage_the_event_sees_the_names_with_remove_and_add_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptEvent([self::named('avery', 'Avery Example')]);

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        $page->assertSee('Avery Example')->assertDontSee('admin/people/'.A::id('avery'), false);
        self::assertControlDisabled($page, 'removeInstructor');
        self::assertControlDisabled($page, 'addInstructor');
        $page->assertDontSee('/instructors/'.A::id('avery').'"', false);
        $this->assertStringNotContainsString('<select', InPlace::part((string) $page->getContent(), 'eventInstructors'));
        $this->assertSame([], $this->api->callsTo('GET', self::COURSE_LIST));
    }

    public function test_add_an_instructor_of_an_event_with_no_course_is_drawn_disabled_for_who_may_not_set_its_instructors(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::MembersPersonListView, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptEvent([], ['type' => 'generalEvent', 'course' => null]);

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        self::assertControlDisabled($page, 'addInstructor');
        $page->assertDontSee('/instructors/new', false);
    }

    public function test_the_card_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        foreach ([[], ['type' => 'generalEvent', 'course' => null]] as $event) {
            $this->assertControlsDisabledNotLeftOut('/admin/events/'.self::EVENT, [PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventPurchaseView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRosterView, PermissionKey::EventsEventWaitlistEntryView], function () use ($event): void {
                $this->scriptEvent([self::named('avery', 'Avery Example')], $event);
                $this->api->fallback('GET', self::COURSE_LIST, 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
                foreach (['registrations', 'purchases', 'waitlistEntries'] as $list) {
                    $this->api->fallback('GET', '/api/v1/events/'.self::EVENT.'/'.$list, 200, A::list([]));
                }
            });
        }
    }

    /**
     * Script the event's page, a draft class by default, naming these instructors.
     *
     * @param  list<array{id: string, name: string}>  $instructors  Who it names.
     * @param  array<string, mixed>  $event  Fields of its calendar part to put in place of the defaults.
     */
    private function scriptEvent(array $instructors, array $event = []): void
    {
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['instructors' => $instructors, ...$event]));
    }

    /**
     * An instructor as an event answers them.
     *
     * @param  string  $word  The word their id is made from.
     * @param  string  $name  Their name.
     * @return array{id: string, name: string, hasPhoto: bool}
     */
    private static function named(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r363688254b4f664cf5d99ce2caf9489d"', 'name' => $name, 'hasPhoto' => false];
    }
}
