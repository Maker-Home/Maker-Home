<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\AddSessionInstructor;
use App\Support\Admin\Sessions\ListingWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Edit and the Instructors card of a session of a run (docs/design.md EVT-15), with the client faked: each
 * asks This session, This and following sessions or All sessions as three plain radios, a choice that would
 * change nothing drawn disabled but This session, which a session that is over still takes, the count on the
 * button alone, and sends the choice, a button of a range sending its own; Post to is drawn
 * disabled for a range and sends nothing then; a session of no run asks nothing; and each press is drawn
 * disabled for a person who may not manage sessions.
 */
final class RangeEditScreensTest extends SessionsScreenTestCase
{
    /** The run's first session. */
    private const string FIRST = 'FirstFirstFirstFirst01';

    /** The path of the session's instructors in the API. */
    private const string SET = '/api/v1/sessions/'.self::EVENT.'/instructors';

    /** A place the session can be posted to. */
    private const string BOARD = 'PlaceBoardPlaceBoardP01';

    /** What a class's edit form sends back as it was drawn. */
    private const array DRAWN = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => self::PROGRAM,
        'private' => '0', 'registration' => 'here', 'agreementsAsked' => '1', 'note' => ''];

    public function test_edit_of_an_event_of_a_run_offers_three_plain_choices_the_button_carries_the_count_and_the_choice_is_sent(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $session = self::ofRun(['thisSession' => [1, 2], 'thisAndFollowing' => [0, 0], 'allSessions' => [4, 3]]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->fallback('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $form = [...self::DRAWN, 'type' => 'class', 'drawn' => self::DRAWN, 'etag' => self::EVENT_TAG];

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'note' => 'Bring gloves.', 'range' => 'allSessions'])->assertSessionHas('admin.done', 'Session saved');
        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'range' => 'allSessions'])->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'note' => 'Bring a jacket.', 'range' => 'thisSession'])->assertSessionHas('admin.done', 'Session saved');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['data-testid="rangeChoice"', '>This session</label>', '>This and following sessions<span class="visually-hidden">, Nothing left to change</span></label>', '>All sessions</label>', 'data-testid="eventTimes"', 'data-testid="eventOwnFields"'], false);
        $this->assertMatchesRegularExpression('#data-testid="range-thisAndFollowing" title="Nothing left to change">\s*<input[^>]*value="thisAndFollowing"\s+disabled>#', $html);
        $page->assertSee('<button type="submit" class="btn btn-primary btn-sm" name="saveRange" value="allSessions" form="eventForm" data-mh-record-save data-testid="saveRange-allSessions" data-mh-shown-when="range:allSessions" hidden>Save 4 sessions</button>', false)->assertSee('<button type="submit" class="btn btn-primary btn-sm" form="eventForm" id="eventHeadSave" data-mh-record-save data-testid="save" data-mh-shown-when="range:thisSession">Save</button>', false);
        $this->assertStringNotContainsString('registered people', InPlace::part($html, 'eventDetails'), 'The form says nothing of who is told: Cancel does.');
        $page->assertDontSee('saveRange-thisAndFollowing', false)->assertDontSee('Save the changes')->assertDontSee('Each session gets');
        $this->assertSame([['note' => 'Bring gloves.', 'range' => 'allSessions'], ['note' => 'Bring a jacket.', 'range' => 'thisSession']], array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body'));
    }

    public function test_post_to_is_drawn_disabled_for_a_range_and_where_the_run_is_posted_is_sent_for_this_event_alone(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/sessionPublishers', 200, A::list([['id' => self::BOARD, 'etag' => '"rb36997a1d236dcfbb4361d66a41384ec"', 'name' => 'Sample board', 'defaults' => ['class' => true, 'event' => true]]]));
        $session = self::managed([
            'recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => ['TU'], 'byMonthDay' => [], 'count' => 4, 'until' => null],
            'ranges' => ['thisSession' => ['sessions' => 1, 'people' => 0], 'thisAndFollowing' => ['sessions' => 4, 'people' => 0], 'allSessions' => ['sessions' => 4, 'people' => 0]],
        ]);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->fallback('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $place = ['shown' => ['class' => '1'], 'default' => ['class' => '1', 'event' => '1'], 'drawn' => '1', 'posted' => []];
        $form = [...self::DRAWN, 'type' => 'class', 'drawn' => self::DRAWN, 'etag' => self::EVENT_TAG, 'note' => 'Bring gloves.', 'listing' => [self::BOARD => $place]];

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'range' => 'thisAndFollowing'])->assertSessionHas('admin.done', 'Session saved');
        $this->patch('/admin/sessions/'.self::EVENT, [...$form, 'range' => 'thisSession'])->assertSessionHas('admin.done', 'Session saved');

        $this->assertMatchesRegularExpression('#<div title="'.ListingWords::SET_ON_THE_FIRST.'" data-testid="listingTicksOff" data-mh-shown-when="range:thisAndFollowing allSessions" hidden>\s*<label class="form-check">\s*<input class="form-check-input" type="checkbox" disabled checked>\s*<span class="form-check-label">Sample board<span class="visually-hidden">, '.ListingWords::SET_ON_THE_FIRST.'</span>#', $html);
        $this->assertStringContainsString('<div data-mh-shown-when="range:thisSession">', $html);
        $sent = array_column($this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'body');
        $this->assertSame(['note' => 'Bring gloves.', 'range' => 'thisAndFollowing'], $sent[0]);
        $this->assertSame([['publisherId' => self::BOARD, 'posted' => false]], $sent[1]['listingChoices'] ?? null);
    }

    public function test_edit_and_the_instructors_card_of_an_event_of_no_run_ask_no_choice(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $session = self::managed(['ranges' => ['thisSession' => ['sessions' => 1, 'people' => 0], 'thisAndFollowing' => null, 'allSessions' => null]], ['instructors' => [self::named('avery', 'Avery Example')]]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM.'/instructors', 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));

        $edit = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $card = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $add = $this->get('/admin/sessions/'.self::EVENT.'/instructors/choose')->assertOk();

        $edit->assertDontSee('name="range"', false)->assertSee('<button type="submit" class="btn btn-primary btn-sm" form="eventForm" id="eventHeadSave" data-mh-record-save data-testid="save">Save</button>', false);
        $card->assertDontSee('name="range"', false)->assertDontSee('Remove from');
        $add->assertDontSee('name="range"', false)->assertSee('<button type="submit" class="btn btn-primary">Add</button>', false);
    }

    public function test_add_and_remove_of_an_instructor_of_a_run_carry_the_choice_and_send_this_events_list_with_it(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $session = self::ofRun(['thisSession' => [1, 0], 'thisAndFollowing' => [3, 0], 'allSessions' => [0, 0]], [], ['instructors' => [self::named('avery', 'Avery Example')]]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM.'/instructors', 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        $this->api->fallback('PUT', self::SET, 200, $session);

        $html = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $add = (string) $this->get('/admin/sessions/'.self::EVENT.'/instructors/choose')->assertOk()->getContent();
        $this->post('/admin/sessions/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddSessionInstructor::PERSON => A::id('blake'), 'range' => 'thisAndFollowing'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $this->delete('/admin/sessions/'.self::EVENT.'/instructors/'.A::id('avery'), ['etag' => self::EVENT_TAG, 'range' => 'thisAndFollowing'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $this->assertStringContainsString('data-testid="rangeChoice"', $add);
        $this->assertMatchesRegularExpression('#data-testid="range-allSessions" title="Nothing left to change">\s*<input[^>]*value="allSessions"\s+disabled>#', $add);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" data-mh-shown-when="range:thisSession">Add</button>', $add);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" name="range" value="thisAndFollowing" data-testid="addRange-thisAndFollowing" data-mh-shown-when="range:thisAndFollowing" hidden>Save 3 sessions</button>', $add);
        $this->assertStringNotContainsString('addRange-allSessions', $add);
        $remove = self::between($html, 'data-testid="removeInstructor"', '</details>');
        $this->assertStringContainsString('data-testid="rangeChoice"', $remove);
        $this->assertMatchesRegularExpression('#name="range" value="thisAndFollowing" form="removeInstructorForm0" data-testid="removeRange-thisAndFollowing" data-mh-shown-when="range:thisAndFollowing" hidden(="")?>Remove from 3 sessions</button>#', $remove);
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-danger" form="removeInstructorForm0"[^>]*data-mh-shown-when="range:thisSession">Remove</button>#', $remove, 'Remove sends, by its form attribute, the form drawn after the session\'s form.');
        $this->assertSame([
            ['personIds' => [A::id('avery'), A::id('blake')], 'range' => 'thisAndFollowing'],
            ['personIds' => [], 'range' => 'thisAndFollowing'],
        ], array_column($this->api->callsTo('PUT', self::SET), 'body'));
    }

    public function test_an_event_of_a_run_that_is_over_offers_and_chooses_this_event_and_a_range_button_sends_its_range(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->scriptChoices();
        $session = self::ofRun(['thisSession' => [0, 0], 'thisAndFollowing' => [3, 0], 'allSessions' => [3, 0]], ['state' => 'published'], ['over' => true, 'started' => true, 'instructors' => [self::named('avery', 'Avery Example')]]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM.'/instructors', 200, A::list([['etag' => '"rb503266f8d13b65ea9ec4150e02e54cb"', 'person' => A::personSummary('blake', 'Blake Example'), 'active' => true]]));
        $this->api->fallback('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->fallback('PUT', self::SET, 200, $session);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('casey', 'Casey Example')]));
        $thisEvent = '#data-testid="range-thisSession">\s*<input[^>]*value="thisSession"(\s+form="[^"]+")?\s+checked(="")?\s*>#';

        $edit = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $card = (string) $this->get('/admin/sessions/'.self::EVENT)->assertOk()->getContent();
        $choose = (string) $this->get('/admin/sessions/'.self::EVENT.'/instructors/choose')->assertOk()->getContent();
        $found = (string) $this->get('/admin/sessions/'.self::EVENT.'/instructors/new?search=ex')->assertOk()->getContent();
        $this->patch('/admin/sessions/'.self::EVENT, [...self::DRAWN, 'type' => 'class', 'drawn' => self::DRAWN, 'etag' => self::EVENT_TAG, 'note' => 'Bring gloves.', 'range' => 'thisAndFollowing']);
        $this->post('/admin/sessions/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddSessionInstructor::PERSON => A::id('blake'), 'range' => 'allSessions']);

        $this->assertMatchesRegularExpression($thisEvent, $edit);
        $this->assertStringContainsString('data-testid="save" data-mh-shown-when="range:thisSession">Save</button>', $edit);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary btn-sm" name="saveRange" value="thisAndFollowing" form="eventForm" data-mh-record-save data-testid="saveRange-thisAndFollowing" data-mh-shown-when="range:thisAndFollowing" hidden>Save 3 sessions</button>', $edit);
        $this->patch('/admin/sessions/'.self::EVENT, [...self::DRAWN, 'type' => 'class', 'drawn' => self::DRAWN, 'etag' => self::EVENT_TAG, 'note' => 'Bring boots.', 'range' => 'thisSession', 'saveRange' => 'allSessions']);
        $this->assertSame('allSessions', $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT)[1]['body']['range'] ?? null, 'A Save of the head, which stands before the form, sends its own range over the choice, whichever Save is pressed.');
        $add = self::between($choose, 'data-mh-modal-body', '</form>');
        $this->assertMatchesRegularExpression($thisEvent, $add);
        $this->assertStringContainsString('data-mh-shown-when="range:thisSession">Add</button>', $add);
        $remove = self::between($card, 'data-testid="removeInstructor"', '</details>');
        $this->assertMatchesRegularExpression($thisEvent, $remove);
        $this->assertStringContainsString('data-mh-shown-when="range:thisSession">Remove</button>', $remove);
        $this->assertMatchesRegularExpression('#name="range" value="allSessions" form="removeInstructorForm0" data-testid="removeRange-allSessions" data-mh-shown-when="range:allSessions" hidden(="")?>Remove from 3 sessions</button>#', $remove);
        $this->assertStringNotContainsString('Nothing left to change', $edit.$add.$remove);
        $this->assertMatchesRegularExpression($thisEvent, $found);
        $this->assertStringContainsString('data-testid="addThisInstructor" data-mh-shown-when="range:thisSession">Add', $found);
        $this->assertSame('thisAndFollowing', $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT)[0]['body']['range'] ?? null);
        $this->assertSame('allSessions', $this->api->callsTo('PUT', self::SET)[0]['body']['range'] ?? null);
    }

    public function test_the_search_for_an_instructor_of_a_run_asks_the_choice_once_and_each_person_carries_the_count(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsProgramInstructorView, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $session = self::ofRun(['thisSession' => [1, 0], 'thisAndFollowing' => [2, 0], 'allSessions' => [5, 0]], [], ['type' => 'event', 'program' => ['id' => 'EventProgramEventProgr01', 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open evening']]);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('casey', 'Casey Example'), A::person('dana', 'Dana Example')]));
        $this->api->respond('PUT', self::SET, 200, $session);

        $found = $this->get('/admin/sessions/'.self::EVENT.'/instructors/new?search=ex')->assertOk();
        $this->post('/admin/sessions/'.self::EVENT.'/instructors', ['etag' => self::EVENT_TAG, AddSessionInstructor::PERSON => A::id('dana'), 'range' => 'allSessions'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $html = (string) $found->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="rangeChoice"'), 'The choice is asked once, for every person found.');
        $this->assertSame(1, substr_count($html, 'data-testid="foundForm"'));
        $found->assertSee('<button type="submit" class="btn btn-outline-primary btn-sm" name="'.AddSessionInstructor::PERSON.'" value="'.A::id('dana').'" form="instructorAdd" data-testid="addThisInstructor-allSessions" data-mh-shown-when="range:allSessions" hidden>Add to 5 sessions<span class="visually-hidden"> Dana Example</span></button>', false);
        $found->assertSee('value="'.A::id('casey').'" form="instructorAdd" data-testid="addThisInstructor" data-mh-shown-when="range:thisSession">Add<span class="visually-hidden"> Casey Example</span></button>', false);
        $this->assertSame(['personIds' => [A::id('dana')], 'range' => 'allSessions'], $this->api->callsTo('PUT', self::SET)[0]['body']);
    }

    public function test_an_admin_who_may_not_manage_events_sees_add_and_remove_of_a_run_disabled(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::ofRun(['thisSession' => [1, 0], 'thisAndFollowing' => [3, 0], 'allSessions' => [3, 0]], [], ['instructors' => [self::named('avery', 'Avery Example')]]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        self::assertControlDisabled($page, 'removeInstructor');
        self::assertControlDisabled($page, 'addInstructor');
        $page->assertDontSee('Remove from')->assertDontSee('data-testid="addRange-', false);
    }

    /**
     * A session of a run as readSession answers it, with what each choice would change.
     *
     * @param  array<string, array{0: int, 1: int}>  $ranges  Each choice's sessions and people.
     * @param  array<string, mixed>  $managed  The facts that manage it in place of the defaults.
     * @param  array<string, mixed>  $session  Fields of its calendar part in place of the defaults.
     * @return array<string, mixed>
     */
    private static function ofRun(array $ranges, array $managed = [], array $session = []): array
    {
        return self::managed([
            'firstOfRunId' => self::FIRST,
            'ranges' => array_map(static fn (array $count): array => ['sessions' => $count[0], 'people' => $count[1]], $ranges),
            ...$managed,
        ], $session);
    }

    /**
     * An instructor as a session answers them.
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
