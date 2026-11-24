<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;

/**
 * A double booking on the admin's event forms (docs/design.md EVT-25): where the save is answered
 * `areaClash`, the form comes back with what was typed, the server's words as a warning, and Save anyway
 * beside Save, which sends the same again with the double booking allowed. Nothing of it is drawn before.
 */
final class DoubleBookingFormsTest extends EventsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    private const string WORDS = 'Area one is held then by Open night, from 19:00 to 22:00.';

    public function test_a_new_event_that_clashes_comes_back_warned_with_what_was_typed_and_save_anyway_sends_it_again(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $this->scriptChoices();
        $this->api->answer('POST', '/api/v1/events', 409, self::refused('areaClash', self::WORDS, ['meetings' => self::WORDS]));
        $this->api->answer('POST', '/api/v1/events', 201, self::managed());
        $typed = ['title' => 'Safety class one', 'place' => ['type' => 'area', 'areaId' => self::AREA], 'meetings' => [['startsAt' => self::typed(self::at('+3 days'))]]];

        $fresh = $this->get('/admin/events/new')->assertOk();
        $this->post('/admin/events', ['idempotencyKey' => self::KEY, ...$typed])->assertRedirect('http://localhost/admin/events/new');
        $page = $this->get('/admin/events/new')->assertOk();
        $this->post('/admin/events', ['idempotencyKey' => self::KEY, ...$typed, 'allowDoubleBooking' => '1'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $fresh->assertDontSee('Save anyway')->assertDontSee('data-testid="doubleBooking"', false);
        $page->assertSee('data-testid="doubleBooking"', false)->assertSee(self::WORDS)->assertSee('value="Safety class one"', false)->assertDontSee('data-testid="refusal"', false);
        $page->assertSee('name="allowDoubleBooking" value="1"', false)->assertSee('Save anyway');
        $calls = $this->api->callsTo('POST', '/api/v1/events');
        $first = (array) $calls[0]['body'];
        $again = (array) $calls[1]['body'];
        $this->assertArrayNotHasKey('allowDoubleBooking', $first);
        $this->assertTrue($again['allowDoubleBooking'] ?? null);
        $this->assertSame($first['meetings'] ?? null, $again['meetings'] ?? null);
    }

    public function test_times_that_clash_in_edit_save_nothing_after_and_save_anyway_sends_the_form_again_with_the_double_booking_allowed(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed();
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 409, self::refused('areaClash', self::WORDS, ['meetings' => self::WORDS]));
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $event);
        $this->api->answer('PATCH', '/api/v1/events/'.self::EVENT, 200, $event);
        $typed = [...self::unchangedEdit($event), 'note' => 'Bring gloves.'];
        $typed['meetings'][0]['startsAt'] = self::typed(self::at('+5 days'));

        $fresh = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();
        $this->patch('/admin/events/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/edit');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT), 'Nothing after the times is saved.');
        $page = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();
        $this->patch('/admin/events/'.self::EVENT, [...$typed, 'allowDoubleBooking' => '1'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $fresh->assertDontSee('Save anyway')->assertDontSee('data-testid="doubleBooking"', false);
        $page->assertSee('data-testid="doubleBooking"', false)->assertSee(self::WORDS)->assertSee('data-testid="saveAnyway">Save anyway</button>', false)->assertDontSee('data-testid="refusal"', false);
        $page->assertSee('value="'.self::typed(self::at('+5 days')).'"', false)->assertSee('Bring gloves.');
        $calls = $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings');
        $this->assertArrayNotHasKey('allowDoubleBooking', (array) $calls[0]['body']);
        $this->assertTrue(((array) $calls[1]['body'])['allowDoubleBooking'] ?? null);
        $this->assertSame(['note' => 'Bring gloves.'], $this->api->callsTo('PATCH', '/api/v1/events/'.self::EVENT)[0]['body'] ?? null, 'Save anyway saves the rest after the times.');
    }

    public function test_a_repeat_that_clashes_after_the_times_were_saved_comes_back_with_the_times_as_saved_and_save_anyway_sends_the_repeat_alone(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $event = self::managed();
        $meeting = $event['meetings'][0];
        $this->api->fallback('GET', '/api/v1/events/'.self::EVENT, 200, $event);
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, $event);
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeat', 409, self::refused('areaClash', self::WORDS, ['recurrence' => self::WORDS]));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeat', 201, ['items' => [self::managed()]]);
        $repeat = ['repeat' => 'weekly', 'recurrence' => ['count' => '2'], 'ends' => 'after'];
        $moved = [...self::unchangedEdit($event), 'idempotencyKey' => self::KEY, ...$repeat];
        $moved['meetings'][0]['startsAt'] = self::typed(self::at('+3 days'));
        $moved['meetings'][0]['endsAt'] = '';

        $this->patch('/admin/events/'.self::EVENT, $moved)->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/edit');
        $page = $this->get('/admin/events/'.self::EVENT.'/edit')->assertOk();
        $key = [];
        preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $key);
        $this->patch('/admin/events/'.self::EVENT, [...self::unchangedEdit($event), 'idempotencyKey' => $key[1] ?? '', ...$repeat, 'allowDoubleBooking' => '1'])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $page->assertSee('data-testid="othersSaved">The other changes were saved.</div>', false);
        $page->assertSee('data-testid="doubleBooking"', false)->assertSee(self::WORDS)->assertSee('data-testid="saveAnyway">Save anyway</button>', false)->assertDontSee('data-testid="refusal"', false);
        $page->assertSee('value="'.self::typed($meeting['startsAt']).'"', false)->assertDontSee('value="'.self::typed(self::at('+3 days')).'"', false);
        $this->assertMatchesRegularExpression('/name="recurrence\[count\]" value="2"/', (string) $page->getContent(), 'The rule is kept as sent.');
        $this->assertNotSame(self::KEY, $key[1] ?? self::KEY, 'Save anyway sends a key of its own.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings'), 'The times were saved once, and Save anyway moves nothing.');
        $call = $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeat')[1];
        $weekday = strtoupper(substr((new \DateTimeImmutable($meeting['startsAt']))->setTimezone(new \DateTimeZone(self::ZONE))->format('D'), 0, 2));
        $this->assertSame(['recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => [$weekday], 'count' => 2], 'allowDoubleBooking' => true], $call['body']);
    }
}
