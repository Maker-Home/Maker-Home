<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;

/**
 * A double booking on the admin's session forms (docs/design.md EVT-25): where the save is answered
 * `areaClash`, the form comes back with what was typed, the server's words as a warning, and Save anyway
 * beside Save, which sends the same again with the double booking allowed. Nothing of it is drawn before.
 */
final class DoubleBookingFormsTest extends SessionsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    private const string WORDS = 'Area one is held then by Open night, from 19:00 to 22:00.';

    public function test_a_new_event_that_clashes_comes_back_warned_with_what_was_typed_and_save_anyway_sends_it_again(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 409, self::refused('areaClash', self::WORDS, ['areas' => self::WORDS]));
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 201, self::managed());
        $typed = ['programId' => self::PROGRAM, 'note' => 'Safety class one', 'place' => ['type' => 'area', 'areaId' => self::AREA], 'areas' => [['areaId' => self::AREA]]];

        $fresh = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();
        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, ...$typed])->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM);
        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();
        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, ...$typed, 'allowDoubleBooking' => '1'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $fresh->assertDontSee('Book anyway')->assertDontSee('data-testid="doubleBooking"', false);
        $page->assertSee('data-testid="doubleBooking"', false)->assertSee(self::WORDS)->assertSee('Safety class one</textarea>', false)->assertDontSee('data-testid="refusal"', false);
        $page->assertSee('name="allowDoubleBooking" value="1"', false)->assertSee('Book anyway');
        $calls = $this->api->callsTo('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions');
        $first = (array) $calls[0]['body'];
        $again = (array) $calls[1]['body'];
        $this->assertArrayNotHasKey('allowDoubleBooking', $first);
        $this->assertTrue($again['allowDoubleBooking'] ?? null);
        $this->assertSame([$first['startsAt'] ?? null, $first['areas'] ?? null], [$again['startsAt'] ?? null, $again['areas'] ?? null]);
    }

    public function test_times_that_clash_in_edit_save_nothing_and_save_anyway_sends_the_form_again_with_the_double_booking_allowed(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $session = self::managed();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 409, self::refused('areaClash', self::WORDS, ['areas' => self::WORDS]));
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $typed = [...self::unchangedEdit($session), 'note' => 'Bring gloves.', 'startsAt' => self::typed(self::at('+5 days'))];

        $fresh = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $this->patch('/admin/sessions/'.self::EVENT, $typed)->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $this->patch('/admin/sessions/'.self::EVENT, [...$typed, 'allowDoubleBooking' => '1'])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $fresh->assertDontSee('Book anyway')->assertDontSee('data-testid="doubleBooking"', false);
        $page->assertSee('data-testid="doubleBooking"', false)->assertSee(self::WORDS)->assertSee('data-testid="saveAnyway">Book anyway</button>', false)->assertDontSee('data-testid="refusal"', false);
        $page->assertSee('value="'.self::typed(self::at('+5 days')).'"', false)->assertSee('Bring gloves.');
        $calls = $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT);
        $this->assertArrayNotHasKey('allowDoubleBooking', (array) $calls[0]['body']);
        $this->assertSame(['note' => 'Bring gloves.', 'startsAt' => substr(self::at('+5 days'), 0, 16).':00Z', 'allowDoubleBooking' => true], $calls[1]['body'] ?? null, 'Save anyway sends the facts and the times again.');
    }

    public function test_a_repeat_that_clashes_after_the_times_were_saved_comes_back_with_the_times_as_saved_and_save_anyway_sends_the_repeat_alone(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();
        $session = self::managed();
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('PATCH', '/api/v1/sessions/'.self::EVENT, 200, $session);
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 409, self::refused('areaClash', self::WORDS, ['recurrence' => self::WORDS]));
        $this->api->respond('POST', '/api/v1/sessions/'.self::EVENT.'/repeat', 201, ['items' => [self::managed()]]);
        $repeat = ['repeat' => 'weekly', 'recurrence' => ['count' => '2'], 'ends' => 'after'];
        $moved = [...self::unchangedEdit($session), 'idempotencyKey' => self::KEY, ...$repeat, 'startsAt' => self::typed(self::at('+3 days')), 'endsAt' => ''];

        $this->patch('/admin/sessions/'.self::EVENT, $moved)->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();
        $key = [];
        preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $key);
        $this->patch('/admin/sessions/'.self::EVENT, [...self::unchangedEdit($session), 'idempotencyKey' => $key[1] ?? '', ...$repeat, 'allowDoubleBooking' => '1'])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $page->assertSee('data-testid="othersSaved">The other changes were saved.</div>', false);
        $page->assertSee('data-testid="doubleBooking"', false)->assertSee(self::WORDS)->assertSee('data-testid="saveAnyway">Book anyway</button>', false)->assertDontSee('data-testid="refusal"', false);
        $page->assertSee('value="'.self::typed($session['startsAt']).'"', false)->assertDontSee('value="'.self::typed(self::at('+3 days')).'"', false);
        $this->assertMatchesRegularExpression('/name="recurrence\[count\]" value="2"/', (string) $page->getContent(), 'The rule is kept as sent.');
        $this->assertNotSame(self::KEY, $key[1] ?? self::KEY, 'Save anyway sends a key of its own.');
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/sessions/'.self::EVENT), 'The times were saved once, and Save anyway moves nothing.');
        $call = $this->api->callsTo('POST', '/api/v1/sessions/'.self::EVENT.'/repeat')[1];
        $weekday = strtoupper(substr((new \DateTimeImmutable($session['startsAt']))->setTimezone(new \DateTimeZone(self::ZONE))->format('D'), 0, 2));
        $this->assertSame(['recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => [$weekday], 'count' => 2], 'allowDoubleBooking' => true], $call['body']);
    }
}
