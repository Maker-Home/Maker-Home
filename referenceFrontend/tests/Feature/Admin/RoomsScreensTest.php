<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\IdempotencyKeys;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin screens for the rooms events are held in (docs/design.md EVT-25): the list, a table that
 * stacks on a phone, with an empty state that says what to do; New and Rename, each a form's own page
 * that the list opens in a modal; Retire behind the "are you sure" box; the API's refusals in its words;
 * and nothing that changes a room offered to a person who only views them.
 */
final class RoomsScreensTest extends AdminScreenTestCase
{
    /** The rooms' path at the API. */
    private const string ROOMS = '/api/v1/rooms';

    /** The header the modal's script sends. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

    /** An idempotency key as a form's page draws one. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /**
     * A room as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function room(string $word, string $name): array
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');

        return ['id' => A::id($word), 'name' => $name, 'retiredAt' => null, 'createdAt' => $now, 'updatedAt' => $now];
    }

    /**
     * A person who keeps the rooms: who views them and manages them.
     */
    private function signInKeepingRooms(): void
    {
        $this->signInHolding(['events.room.view', 'events.room.manage']);
    }

    public function test_the_rooms_are_a_table_with_new_rename_and_retire_for_a_person_who_manages_them(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('GET', self::ROOMS, 200, A::list([self::room('first', 'Room one'), self::room('second', 'Room two')], 'roomsNext'));

        $page = $this->get('/admin/rooms');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Rooms');
        $page->assertSee('A room is any place an event is held, named the way people here call it: a classroom, a workshop, or the color of a door.');
        $page->assertSeeInOrder(['Room one', 'Room two']);
        $page->assertSee('<td data-label="Name">Room one</td>', false);
        $page->assertSee('href="http://localhost/admin/rooms/new" data-mh-modal data-testid="newRoom">New room</a>', false);
        $page->assertSee('href="http://localhost/admin/rooms/'.A::id('first').'/rename" data-mh-modal="">Rename</a>', false);
        $page->assertSee('<summary class="btn btn-outline-danger btn-sm">Delete</summary>', false);
        $page->assertSee('Delete Room two?')->assertSee('It is kept in the history and can no longer be used. Events that name it keep its name.');
        $page->assertSee('action="http://localhost/admin/rooms/'.A::id('second').'"', false)->assertSee('name="_method" value="DELETE"', false);
        $page->assertSee('href="http://localhost/admin/rooms?cursor=roomsNext"', false);
        $page->assertDontSee('apacity');
    }

    public function test_a_person_who_only_views_the_rooms_sees_them_and_nothing_that_changes_one(): void
    {
        $this->signInHolding(['events.room.view']);
        $this->api->answer('GET', self::ROOMS, 200, A::list([self::room('first', 'Room one')]));

        $page = $this->get('/admin/rooms');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Rooms');
        self::assertMenuLacks($page, 'Event categories');
        $page->assertSee('<td data-label="Name">Room one</td>', false);
        $page->assertDontSee('New room')->assertDontSee('>Rename</a>', false)->assertDontSee('Delete')->assertDontSee('What can be done');
        $page->assertDontSee('data-mh-modal=""', false)->assertDontSee('href="http://localhost/admin/rooms/new"', false)->assertDontSee('data-mh-confirm-action', false);
    }

    public function test_an_empty_list_tells_a_person_who_manages_rooms_to_add_the_first(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('GET', self::ROOMS, 200, A::list([]));

        $page = $this->get('/admin/rooms');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="noRooms"', false)->assertSee('No room yet. Add the first place events are held in, and it can be chosen for an event.');
        $page->assertSee('<div class="mh-empty__action"><a class="btn btn-primary" href="http://localhost/admin/rooms/new" data-mh-modal>New room</a></div>', false);
        $page->assertDontSee('<table', false);
    }

    public function test_an_empty_list_tells_a_person_who_only_views_who_adds_the_rooms(): void
    {
        $this->signInHolding(['events.room.view']);
        $this->api->answer('GET', self::ROOMS, 200, A::list([]));

        $page = $this->get('/admin/rooms');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="noRooms"', false)->assertSee('No room yet. An admin who keeps the rooms adds them here.')->assertDontSee('New room');
    }

    public function test_a_person_the_api_refuses_the_rooms_is_shown_its_words_and_not_offered_them_in_the_menu(): void
    {
        $this->signInHolding(['members.person.list']);
        $this->api->answer('GET', self::ROOMS, 403, A::refusal('permissionMissing', 'You may not see the rooms.', permission: 'events.room.view'));

        $page = $this->get('/admin/rooms');

        self::assertAdminPage($page, 403);
        $page->assertSee('You may not see the rooms.')->assertDontSee('A developer\'s message the page never shows.');
        self::assertMenuLacks($page, 'Rooms');
    }

    public function test_the_two_entries_stand_in_the_group_events_each_offered_by_the_key_its_page_asks(): void
    {
        $entries = [];
        foreach ($this->app->make(AdminMenu::class)->entries() as $entry) {
            $entries[$entry->label] = $entry;
        }

        $this->assertInstanceOf(AdminMenuEntry::class, $entries['Rooms'] ?? null);
        $this->assertInstanceOf(AdminMenuEntry::class, $entries['Event categories'] ?? null);
        $this->assertSame(AdminMenuGroup::Events, $entries['Rooms']->group);
        $this->assertSame(AdminMenuGroup::Events, $entries['Event categories']->group);
        $this->assertSame([PermissionKey::EventsRoomView], $entries['Rooms']->permissions);
        $this->assertSame([PermissionKey::EventsCategoryManage], $entries['Event categories']->permissions);
        $this->assertLessThan($entries['Event categories']->position, $entries['Rooms']->position);
    }

    public function test_the_new_rooms_form_is_a_modals_page_that_asks_the_name_alone_and_carries_a_key(): void
    {
        $this->signInKeepingRooms();

        $page = $this->get('/admin/rooms/new', self::FROM_MODAL);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-mh-modal-body'));
        $page->assertSee('data-mh-modal-title="New room"', false)->assertSee('data-testid="roomForm"', false)->assertSee('>Add the room</button>', false);
        $page->assertSee('<a class="btn btn-link" href="http://localhost/admin/rooms" data-mh-modal-close>Cancel</a>', false);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', $html);
        preg_match('#<form class="mh-modal__form".*?</form>#s', $html, $form);
        $this->assertSame(1, preg_match_all('#<(input|select|textarea)\b(?![^>]*type="hidden")#', $form[0] ?? ''), 'The form asks the name and nothing else.');
        $page->assertSee('id="room-name" name="name"', false)->assertDontSee('apacity');
    }

    public function test_a_new_room_is_sent_with_its_key_and_the_list_says_it_was_added(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('POST', self::ROOMS, 201, self::room('made', 'Room three'));

        $this->post('/admin/rooms', ['name' => 'Room three', IdempotencyKeys::FIELD => self::KEY])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/rooms')->assertSessionHas(AdminFeedback::DONE, 'The room was added.');

        $sent = $this->api->callsTo('POST', self::ROOMS);
        $this->assertCount(1, $sent);
        $this->assertSame(['name' => 'Room three'], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
    }

    public function test_a_form_sent_twice_sends_one_key_so_the_api_makes_one_room(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('POST', self::ROOMS, 201, self::room('made', 'Room three'));

        $this->post('/admin/rooms', ['name' => 'Room three', IdempotencyKeys::FIELD => self::KEY])->assertStatus(303);
        $this->post('/admin/rooms', ['name' => 'Room three', IdempotencyKeys::FIELD => self::KEY])->assertStatus(303);

        $sent = $this->api->callsTo('POST', self::ROOMS);
        $this->assertCount(2, $sent);
        $this->assertSame([self::KEY, self::KEY], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $sent), 'Both carry the one key, and the API answers the second with the first room.');
    }

    public function test_after_an_answer_whose_outcome_is_not_known_the_form_carries_the_same_key_again(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('POST', self::ROOMS, 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));

        $this->post('/admin/rooms', ['name' => 'Room three', IdempotencyKeys::FIELD => self::KEY])->assertRedirect('http://localhost/admin/rooms/new');
        $again = $this->get('/admin/rooms/new');

        $again->assertSee('value="'.self::KEY.'"', false)->assertSee('The member system is busy. Try again in a moment.');
    }

    public function test_a_refused_name_is_drawn_in_the_modal_on_its_field_in_the_apis_words_with_what_was_typed(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('POST', self::ROOMS, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the room a name of at most 200 characters.']));
        $long = str_repeat('Room ', 41);

        $this->from('/admin/rooms')->post('/admin/rooms', ['name' => $long, IdempotencyKeys::FIELD => self::KEY], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/rooms/new');
        $again = $this->get('/admin/rooms/new', self::FROM_MODAL);

        $again->assertOk()->assertSee('data-mh-modal-refusal', false)->assertSee('Some of what was entered needs another look.')->assertSee('Give the room a name of at most 200 characters.');
        $again->assertDontSee('A developer\'s message the page never shows.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="room-name"/', (string) $again->getContent());
        $again->assertSee('value="'.e($long).'"', false);
    }

    public function test_a_room_saved_from_the_modal_closes_it_and_the_list_is_drawn_again(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('POST', self::ROOMS, 201, self::room('made', 'Room three'));

        $this->from('/admin/rooms')->post('/admin/rooms', ['name' => 'Room three', IdempotencyKeys::FIELD => self::KEY], self::FROM_MODAL)
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/rooms');
    }

    public function test_the_rename_form_starts_with_the_name_the_list_gives_found_on_a_later_page(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('GET', self::ROOMS, 200, A::list([self::room('first', 'Room one')], 'later'));
        $this->api->answer('GET', self::ROOMS, 200, A::list([self::room('second', 'Room two')]));

        $page = $this->get('/admin/rooms/'.A::id('second').'/rename', self::FROM_MODAL);

        self::assertAdminPage($page);
        $page->assertSee('data-mh-modal-title="Rename the room"', false)->assertSee('Now called Room two. Events that name it show the new name.');
        $page->assertSee('id="rename-name" name="name"', false)->assertSee('value="Room two"', false)->assertSee('name="_method" value="PATCH"', false);
        $page->assertSee('action="http://localhost/admin/rooms/'.A::id('second').'"', false)->assertSee('>Save the name</button>', false);
        $calls = $this->api->callsTo('GET', self::ROOMS);
        $this->assertCount(2, $calls);
        $this->assertSame(['cursor' => 'later', 'limit' => '200'], $calls[1]['query']);
    }

    public function test_the_rename_form_of_a_room_on_no_page_is_not_found(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('GET', self::ROOMS, 200, A::list([self::room('first', 'Room one')]));

        $this->get('/admin/rooms/'.A::id('gone').'/rename')->assertNotFound();
    }

    public function test_a_rename_sends_the_new_name_and_the_list_says_so(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('PATCH', self::ROOMS.'/'.A::id('first'), 200, self::room('first', 'Room nine'));

        $this->patch('/admin/rooms/'.A::id('first'), ['name' => 'Room nine'])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/rooms')->assertSessionHas(AdminFeedback::DONE, 'The room was renamed.');

        $this->assertSame(['name' => 'Room nine'], $this->api->callsTo('PATCH', self::ROOMS.'/'.A::id('first'))[0]['body']);
    }

    public function test_a_refused_rename_goes_back_to_its_form_with_the_apis_words_and_the_name_typed(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('PATCH', self::ROOMS.'/'.A::id('first'), 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the room a name.']));
        $this->api->answer('GET', self::ROOMS, 200, A::list([self::room('first', 'Room one')]));

        $this->from('/admin/rooms')->patch('/admin/rooms/'.A::id('first'), ['name' => 'Room typed'], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/rooms/'.A::id('first').'/rename');
        $again = $this->get('/admin/rooms/'.A::id('first').'/rename', self::FROM_MODAL);

        $again->assertSee('data-mh-modal-refusal', false)->assertSee('Give the room a name.')->assertDontSee('A developer\'s message the page never shows.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="rename-name"/', (string) $again->getContent());
        $again->assertSee('value="Room typed"', false)->assertDontSee('value="Room one"', false);
    }

    public function test_retiring_sends_the_retire_and_the_list_says_events_keep_the_name(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('DELETE', self::ROOMS.'/'.A::id('first'), 200, ['retiredAt' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z')] + self::room('first', 'Room one'));
        $this->api->answer('GET', self::ROOMS, 200, A::list([]));

        $this->from('/admin/rooms')->delete('/admin/rooms/'.A::id('first'))
            ->assertRedirect('http://localhost/admin/rooms')->assertSessionHas(AdminFeedback::DONE, 'The room was deleted. Events that name it keep its name.');
        $this->assertCount(1, $this->api->callsTo('DELETE', self::ROOMS.'/'.A::id('first')));
        $this->get('/admin/rooms')->assertSee('The room was deleted. Events that name it keep its name.');
    }

    public function test_a_refused_retire_is_shown_at_the_top_of_the_list_in_the_apis_words(): void
    {
        $this->signInKeepingRooms();
        $this->api->answer('DELETE', self::ROOMS.'/'.A::id('first'), 404, A::refusal('notFound', 'That room is not on file.'));
        $this->api->answer('GET', self::ROOMS, 200, A::list([self::room('second', 'Room two')]));

        $this->from('/admin/rooms')->delete('/admin/rooms/'.A::id('first'))->assertRedirect('http://localhost/admin/rooms');
        $page = $this->get('/admin/rooms');

        $page->assertSee('data-testid="refusal"', false)->assertSee('That room is not on file.')->assertDontSee('A developer\'s message the page never shows.');
    }
}
