<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Words;

/**
 * A queue's items (docs/design.md QUE-2): what each is about, who took it and its notes, taking,
 * letting go and adding a note, with every refusal in the API's words beside the item.
 */
final class QueuesTest extends AdminTestCase
{
    private const string ITEM = 'ItemItemItemItemItem01';

    private const string ITEMS = '/api/v1/queues/guardianMissing/items';

    public function test_a_queues_items_show_their_person_who_took_them_and_their_notes(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([
            self::item(['takenBy' => ['id' => self::THIRD, 'name' => 'Third Person'], 'takenAt' => self::at('-2 hours'), 'notes' => [
                ['id' => 'NoteNoteNoteNoteNote01', 'by' => ['id' => self::THIRD, 'name' => 'Third Person'], 'at' => self::at('-1 hour'), 'text' => 'Called the <b>family</b>.'],
            ]]),
        ], 'nextItems'));

        $response = $this->get('/admin/queues/guardianMissing')->assertOk();

        $response->assertSee('href="http://localhost/admin/people/'.self::OTHER.'"', false);
        $response->assertSee('Third Person, '.Words::moment(new \DateTimeImmutable(self::at('-2 hours'))));
        $response->assertSee('Called the &lt;b&gt;family&lt;/b&gt;.', false);
        $response->assertDontSee('Take it');
        $response->assertDontSee('Let it go');
        $response->assertSee('href="http://localhost/admin/queues/guardianMissing?cursor=nextItems"', false);
        self::assertEveryFormCarriesTheToken($response);
        self::assertNothingInline($response);
    }

    public function test_a_note_whose_writer_the_caller_may_not_see_shows_its_moment_alone(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([
            self::item(['notes' => [
                ['id' => 'NoteNoteNoteNoteNote01', 'by' => null, 'at' => self::at('-1 hour'), 'text' => 'Left a message.'],
            ]]),
        ]));

        $response = $this->get('/admin/queues/guardianMissing')->assertOk();

        $response->assertSee(Words::moment(new \DateTimeImmutable(self::at('-1 hour'))));
        $response->assertSee('Left a message.');
    }

    public function test_the_taken_filter_is_asked_of_the_api(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([]));

        $this->get('/admin/queues/guardianMissing?taken=no')->assertOk()->assertSee('data-testid="emptyQueue"', false);

        $this->assertSame(['taken' => 'false'], $this->api->callsTo('GET', self::ITEMS)[0]['query']);
    }

    public function test_an_item_nobody_took_can_be_taken_and_one_the_person_took_let_go(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item()]));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item(['takenBy' => ['id' => self::ME, 'name' => 'Me'], 'takenAt' => self::at('-2 hours')])]));

        $this->get('/admin/queues/guardianMissing')->assertSee('Take it')->assertDontSee('Let it go');
        $this->get('/admin/queues/guardianMissing')->assertSee('Let it go')->assertDontSee('Take it');
    }

    public function test_taking_an_item_puts_the_person_as_its_taker_and_says_so(): void
    {
        $this->holding();
        $this->api->answer('PUT', self::ITEMS.'/'.self::ITEM.'/taker', 200, self::item(['takenBy' => ['id' => self::ME, 'name' => 'Me'], 'takenAt' => self::at('-2 hours')]));
        $this->api->answer('GET', self::ITEMS, 200, self::page([]));

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/take', ['taken' => 'no'])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/queues/guardianMissing?taken=no');

        $this->assertCount(1, $this->api->callsTo('PUT', self::ITEMS.'/'.self::ITEM.'/taker'));
        $this->get('/admin/queues/guardianMissing?taken=no')->assertSee('data-testid="done"', false)->assertSee('The item is yours.');
    }

    public function test_an_item_another_person_took_is_refused_in_the_apis_words_beside_it(): void
    {
        $this->holding();
        $this->api->answer('PUT', self::ITEMS.'/'.self::ITEM.'/taker', 409, self::refusal('takenByAnother', 'Someone else took this item first.'));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item()]));

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/take')->assertStatus(303);

        $this->get('/admin/queues/guardianMissing')->assertSee('data-code="takenByAnother"', false)->assertSee('Someone else took this item first.');
    }

    public function test_letting_go_of_an_item_releases_it(): void
    {
        $this->holding();
        $this->api->answer('DELETE', self::ITEMS.'/'.self::ITEM.'/taker', 204);

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/release')->assertStatus(303)->assertSessionHas('adminDone', 'You let go of the item.');

        $this->assertCount(1, $this->api->callsTo('DELETE', self::ITEMS.'/'.self::ITEM.'/taker'));
    }

    public function test_a_note_is_sent_as_typed_and_a_refused_one_is_marked_on_its_field_and_kept(): void
    {
        $this->holding();
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/notes', 201, self::item());
        $this->api->answer('POST', self::ITEMS.'/'.self::ITEM.'/notes', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['text' => 'A note is at most 2000 characters.']));
        $this->api->answer('GET', self::ITEMS, 200, self::page([self::item()]));

        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/notes', ['text' => '  Left a message.  '])->assertSessionHas('adminDone', 'The note was added.');
        $this->post('/admin/queues/guardianMissing/items/'.self::ITEM.'/notes', ['text' => 'Too long a note'])->assertStatus(303);
        $page = $this->get('/admin/queues/guardianMissing');

        $this->assertSame(['text' => '  Left a message.  '], $this->api->callsTo('POST', self::ITEMS.'/'.self::ITEM.'/notes')[0]['body']);
        $page->assertSee('A note is at most 2000 characters.')->assertSee('is-invalid', false)->assertSee('Too long a note');
    }

    public function test_a_queue_the_api_will_not_show_is_its_refusal_and_an_unknown_key_is_not_found(): void
    {
        $this->holding();
        $this->api->answer('GET', self::ITEMS, 403, self::refusal('permissionMissing', 'You may not see this queue.'));

        $this->get('/admin/queues/guardianMissing')->assertForbidden()->assertSee('You may not see this queue.');
        $this->get('/admin/queues/noSuchQueue')->assertNotFound();
    }

    /**
     * A queue item about a person, as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function item(array $fields = []): array
    {
        return [
            'id' => self::ITEM,
            'queueKey' => 'guardianMissing',
            'record' => ['kind' => 'person', 'id' => self::OTHER],
            'person' => ['id' => self::OTHER, 'name' => 'Young Person'],
            'since' => self::at('-1 day'),
            'takenBy' => null,
            'takenAt' => null,
            'notes' => [],
            ...$fields,
        ];
    }
}
