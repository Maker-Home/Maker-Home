<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\AddEventInstructor;
use App\Support\Admin\Events\ListingWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Edit and the Instructors card of an event of a run (docs/design.md EVT-15), with the client faked: each
 * asks This event, This and following events or All events as three plain radios, a choice that would
 * change nothing drawn disabled but This event, which an event that is over still takes, the count on the
 * button alone, and sends the choice, a button of a range sending its own; Post to is drawn
 * disabled for a range and sends nothing then; an event of no run asks nothing; and each press is drawn
 * disabled for a person who may not manage events.
 */
final class RangeEditScreensTest extends EventsScreenTestCase
{
    /** The run's first event. */
    private const string FIRST = 'FirstFirstFirstFirst01';

    /** The path of the event's instructors in the API. */
    private const string SET = '/api/v1/events/'.self::EVENT.'/instructors';

    /** A place the event can be posted to. */
    private const string BOARD = 'PlaceBoardPlaceBoardP01';

    /** What a class's edit form sends back as it was drawn. */
    private const array DRAWN = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'courseId' => self::COURSE,
        'private' => '0', 'registration' => 'here', 'agreementsAsked' => '1', 'note' => ''];

    public function test_edit_of_an_event_of_a_run_offers_three_plain_choices_the_button_carries_the_count_and_the_choice_is_sent(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::ofRun(['thisEvent' => [1, 2], 'thisAndFollowing' => [0, 0], 'allEvents' => [4, 3]]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->fallback('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $form = [...self::DRAWN, 'type' => 'class', 'drawn' => self::DRAWN, 'etag' => self::EVENT_TAG];

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'note' => 'Bring gloves.', 'range' => 'allEvents'])->assertSessionHas('admin.done', 'Event saved');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'range' => 'allEvents'])->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'note' => 'Bring a jacket.', 'range' => 'thisEvent'])->assertSessionHas('admin.done', 'Event saved');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="rangeChoice"', '>This event</label>', '>This and following events<span class="visually-hidden">, Nothing left to change</span></label>', '>All events</label>', 'data-testid="eventOwnFields"', 'data-testid="eventTimes"'], false);
        $this->assertMatchesRegularExpression('#data-testid="range-thisAndFollowing" title="Nothing left to change">\s*<input[^>]*value="thisAndFollowing"\s+disabled>#', $html);
        $page->assertSee('<button type="submit" class="btn btn-primary btn-sm" name="saveRange" value="allEvents" form="eventForm" data-mh-record-save data-testid="saveRange-allEvents" data-mh-shown-when="range:allEvents" hidden>Save 4 events</button>', false)->assertSee('<button type="submit" class="btn btn-primary btn-sm" form="eventForm" id="eventHeadSave" data-mh-record-save data-testid="save" data-mh-shown-when="range:thisEvent">Save</button>', false);
        $this->assertStringNotContainsString('registered people', InPlace::part($html, 'eventDetails'), 'The form says nothing of who is told: Cancel does.');
        $page->assertDontSee('saveRange-thisAndFollowing', false)->assertDontSee('Save the changes')->assertDontSee('Each event gets');
        $this->assertSame([['note' => 'Bring gloves.', 'range' => 'allEvents'], ['note' => 'Bring a jacket.', 'range' => 'thisEvent']], array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body'));
    }

    public function test_post_to_is_drawn_disabled_for_a_range_and_where_the_run_is_posted_is_sent_for_this_event_alone(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/eventPublishers', 200, A::list([['id' => self::BOARD, 'etag' => '"rb36997a1d236dcfbb4361d66a41384ec"', 'name' => 'Sample board', 'defaults' => ['class' => true, 'generalEvent' => true]]]));
        $event = self::managed([
            'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU'], 'byMonthDay' => [], 'count' => 4, 'until' => null],
            'ranges' => ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => ['events' => 4, 'people' => 0], 'allEvents' => ['events' => 4, 'people' => 0]],
        ]);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->fallback('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $place = ['shown' => ['class' => '1'], 'default' => ['class' => '1', 'generalEvent' => '1'], 'drawn' => '1', 'posted' => []];
        $form = [...self::DRAWN, 'type' => 'class', 'drawn' => self::DRAWN, 'etag' => self::EVENT_TAG, 'note' => 'Bring gloves.', 'listing' => [self::BOARD => $place]];

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'range' => 'thisAndFollowing'])->assertSessionHas('admin.done', 'Event saved');
        $this->patch('/admin/events/'.self::EVENT, [...$form, 'range' => 'thisEvent'])->assertSessionHas('admin.done', 'Event saved');

        $this->assertMatchesRegularExpression('#<div title="'.ListingWords::SET_ON_THE_FIRST.'" data-testid="listingTicksOff" data-mh-shown-when="range:thisAndFollowing allEvents" hidden>\s*<label class="form-check">\s*<input class="form-check-input" type="checkbox" disabled checked>\s*<span class="form-check-label">Sample board<span class="visually-hidden">, '.ListingWords::SET_ON_THE_FIRST.'</span>#', $html);
        $this->assertStringContainsString('<div data-mh-shown-when="range:thisEvent">', $html);
        $sent = array_column($this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'body');
        $this->assertSame(['note' => 'Bring gloves.', 'range' => 'thisAndFollowing'], $sent[0]);
        $this->assertSame([['publisherId' => self::BOARD, 'posted' => false]], $sent[1]['listingChoices'] ?? null);
    }

    public function test_edit_and_the_instructors_card_of_an_event_of_no_run_ask_no_choice(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed(['ranges' => ['thisEvent' => ['events' => 1, 'people' => 0], 'thisAndFollowing' => null, 'allEvents' => null]], ['instructors' => [self::named('avery', 'Avery Example')]]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));

        $edit = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $card = $this->get('/admin/events/'.self::EVENT)->assertOk();
        $add = $this->get('/admin/events/'.self::EVENT.'/instructors/choose')->assertOk();

        $edit->assertDontSee('name="range"', false)->assertSee('<button type="submit" class="btn btn-primary btn-sm" form="eventForm" id="eventHeadSave" data-mh-record-save data-testid="save">Save</button>', false);
        $card->assertDontSee('name="range"', false)->assertDontSee('Remove from');
        $add->assertDontSee('name="range"', false)->assertSee('<button type="submit" class="btn btn-primary">Add</button>', false);
    }

    public function test_add_and_remove_of_an_instructor_of_a_run_carry_the_choice_and_send_this_events_list_with_it(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $event = self::ofRun(['thisEvent' => [1, 0], 'thisAndFollowing' => [3, 0], 'allEvents' => [0, 0]], [], ['instructors' => [self::named('avery', 'Avery Example')]]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        $this->api->fallback('PUT', self::SET, 200, $event);

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $add = (string) $this->get('/admin/events/'.self::EVENT.'/instructors/choose')->assertOk()->getContent();
        $this->post('/admin/events/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddEventInstructor::PERSON => A::id('blake'), 'range' => 'thisAndFollowing'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);
        $this->delete('/admin/events/'.self::EVENT.'/instructors/'.A::id('avery'), ['etag' => self::EVENT_TAG, 'range' => 'thisAndFollowing'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertStringContainsString('data-testid="rangeChoice"', $add);
        $this->assertMatchesRegularExpression('#data-testid="range-allEvents" title="Nothing left to change">\s*<input[^>]*value="allEvents"\s+disabled>#', $add);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" data-mh-shown-when="range:thisEvent">Add</button>', $add);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" name="range" value="thisAndFollowing" data-testid="addRange-thisAndFollowing" data-mh-shown-when="range:thisAndFollowing" hidden>Save 3 events</button>', $add);
        $this->assertStringNotContainsString('addRange-allEvents', $add);
        $remove = self::between($html, 'data-testid="removeInstructor"', '</details>');
        $this->assertStringContainsString('data-testid="rangeChoice"', $remove);
        $this->assertMatchesRegularExpression('#name="range" value="thisAndFollowing" data-testid="removeRange-thisAndFollowing" data-mh-shown-when="range:thisAndFollowing" hidden(="")?>Remove from 3 events</button>#', $remove);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger" data-mh-shown-when="range:thisEvent">Remove</button>', $remove);
        $this->assertSame([
            ['personIds' => [A::id('avery'), A::id('blake')], 'range' => 'thisAndFollowing'],
            ['personIds' => [], 'range' => 'thisAndFollowing'],
        ], array_column($this->api->callsTo('PUT', self::SET), 'body'));
    }

    public function test_an_event_of_a_run_that_is_over_offers_and_chooses_this_event_and_a_range_button_sends_its_range(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->scriptChoices();
        $event = self::ofRun(['thisEvent' => [0, 0], 'thisAndFollowing' => [3, 0], 'allEvents' => [3, 0]], ['state' => 'published'], ['over' => true, 'started' => true, 'instructors' => [self::named('avery', 'Avery Example')]]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->fallback('GET', '/api/v1/courses/'.self::COURSE.'/instructors', 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        $this->api->fallback('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->fallback('PUT', self::SET, 200, $event);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('casey', 'Casey Example')]));
        $thisEvent = '#data-testid="range-thisEvent">\s*<input[^>]*value="thisEvent"\s+checked(="")?\s*>#';

        $edit = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $card = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();
        $choose = (string) $this->get('/admin/events/'.self::EVENT.'/instructors/choose')->assertOk()->getContent();
        $found = (string) $this->get('/admin/events/'.self::EVENT.'/instructors/new?search=ex')->assertOk()->getContent();
        $this->patch('/admin/events/'.self::EVENT, [...self::DRAWN, 'type' => 'class', 'drawn' => self::DRAWN, 'etag' => self::EVENT_TAG, 'note' => 'Bring gloves.', 'range' => 'thisAndFollowing']);
        $this->post('/admin/events/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddEventInstructor::PERSON => A::id('blake'), 'range' => 'allEvents']);

        $this->assertMatchesRegularExpression($thisEvent, $edit);
        $this->assertStringContainsString('data-testid="save" data-mh-shown-when="range:thisEvent">Save</button>', $edit);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary btn-sm" name="saveRange" value="thisAndFollowing" form="eventForm" data-mh-record-save data-testid="saveRange-thisAndFollowing" data-mh-shown-when="range:thisAndFollowing" hidden>Save 3 events</button>', $edit);
        $this->patch('/admin/events/'.self::EVENT, [...self::DRAWN, 'type' => 'class', 'drawn' => self::DRAWN, 'etag' => self::EVENT_TAG, 'note' => 'Bring boots.', 'range' => 'thisEvent', 'saveRange' => 'allEvents']);
        $this->assertSame('allEvents', $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[1]['body']['range'] ?? null, 'A Save of the head, which stands before the form, sends its own range over the choice, whichever Save is pressed.');
        $add = self::between($choose, 'data-mh-modal-body', '</form>');
        $this->assertMatchesRegularExpression($thisEvent, $add);
        $this->assertStringContainsString('data-mh-shown-when="range:thisEvent">Add</button>', $add);
        $remove = self::between($card, 'data-testid="removeInstructor"', '</details>');
        $this->assertMatchesRegularExpression($thisEvent, $remove);
        $this->assertStringContainsString('data-mh-shown-when="range:thisEvent">Remove</button>', $remove);
        $this->assertMatchesRegularExpression('#name="range" value="allEvents" data-testid="removeRange-allEvents" data-mh-shown-when="range:allEvents" hidden(="")?>Remove from 3 events</button>#', $remove);
        $this->assertStringNotContainsString('Nothing left to change', $edit.$add.$remove);
        $this->assertMatchesRegularExpression($thisEvent, $found);
        $this->assertStringContainsString('data-testid="addThisInstructor" data-mh-shown-when="range:thisEvent">Add', $found);
        $this->assertSame('thisAndFollowing', $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['body']['range'] ?? null);
        $this->assertSame('allEvents', $this->api->callsTo('PUT', self::SET)[0]['body']['range'] ?? null);
    }

    public function test_the_search_for_an_instructor_of_a_run_asks_the_choice_once_and_each_person_carries_the_count(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView, PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsCourseInstructorView, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $event = self::ofRun(['thisEvent' => [1, 0], 'thisAndFollowing' => [2, 0], 'allEvents' => [5, 0]], [], ['type' => 'generalEvent', 'course' => null]);
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('casey', 'Casey Example'), A::person('dana', 'Dana Example')]));
        $this->api->respond('PUT', self::SET, 200, $event);

        $found = $this->get('/admin/events/'.self::EVENT.'/instructors/new?search=ex')->assertOk();
        $this->post('/admin/events/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddEventInstructor::PERSON => A::id('dana'), 'range' => 'allEvents'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $html = (string) $found->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="rangeChoice"'), 'The choice is asked once, for every person found.');
        $this->assertSame(1, substr_count($html, 'data-testid="foundForm"'));
        $found->assertSee('<button type="submit" class="btn btn-outline-primary btn-sm" name="'.AddEventInstructor::PERSON.'" value="'.A::id('dana').'" form="instructorAdd" data-testid="addThisInstructor-allEvents" data-mh-shown-when="range:allEvents" hidden>Add to 5 events<span class="visually-hidden"> Dana Example</span></button>', false);
        $found->assertSee('value="'.A::id('casey').'" form="instructorAdd" data-testid="addThisInstructor" data-mh-shown-when="range:thisEvent">Add<span class="visually-hidden"> Casey Example</span></button>', false);
        $this->assertSame(['personIds' => [A::id('dana')], 'range' => 'allEvents'], $this->api->callsTo('PUT', self::SET)[0]['body']);
    }

    public function test_an_admin_who_may_not_manage_events_sees_add_and_remove_of_a_run_disabled(): void
    {
        $this->holding(PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::ofRun(['thisEvent' => [1, 0], 'thisAndFollowing' => [3, 0], 'allEvents' => [3, 0]], [], ['instructors' => [self::named('avery', 'Avery Example')]]));

        $page = $this->get('/admin/events/'.self::EVENT)->assertOk();

        self::assertControlDisabled($page, 'removeInstructor');
        self::assertControlDisabled($page, 'addInstructor');
        $page->assertDontSee('Remove from')->assertDontSee('data-testid="addRange-', false);
    }

    /**
     * An event of a run as readEvent answers it, with what each choice would change.
     *
     * @param  array<string, array{0: int, 1: int}>  $ranges  Each choice's events and people.
     * @param  array<string, mixed>  $managed  The facts that manage it in place of the defaults.
     * @param  array<string, mixed>  $event  Fields of its calendar part in place of the defaults.
     * @return array<string, mixed>
     */
    private static function ofRun(array $ranges, array $managed = [], array $event = []): array
    {
        return self::managed([
            'firstOfRunId' => self::FIRST,
            'ranges' => array_map(static fn (array $count): array => ['events' => $count[0], 'people' => $count[1]], $ranges),
            ...$managed,
        ], $event);
    }

    /**
     * An instructor as an event answers them.
     *
     * @param  string  $word  The word their id is made from.
     * @param  string  $name  Their name.
     * @return array{id: string, etag: string, name: string, photoUrl: ?string}
     */
    private static function named(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r363688254b4f664cf5d99ce2caf9489d"', 'name' => $name, 'photoUrl' => null];
    }

    /**
     * The part of a page from one mark to the first end after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  What ends it.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, "The page holds {$from}.");
        $end = strpos($html, $to, $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
