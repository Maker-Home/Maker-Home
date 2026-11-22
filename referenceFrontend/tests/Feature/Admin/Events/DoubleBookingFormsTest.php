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
        $this->holding(PermissionKey::EventsEventManage);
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

    public function test_the_times_form_that_clashes_offers_save_anyway_which_sends_the_meetings_again(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->scriptChoices();
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 409, self::refused('areaClash', self::WORDS, ['meetings' => self::WORDS]));
        $this->api->answer('PUT', '/api/v1/events/'.self::EVENT.'/meetings', 200, self::managed());
        $typed = ['meetings' => [['startsAt' => self::typed(self::at('+5 days'))]], 'place' => ['type' => 'area', 'areaId' => self::AREA], 'etag' => self::EVENT_TAG];

        $this->put('/admin/events/'.self::EVENT.'/meetings', $typed)->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/meetings');
        $page = $this->get('/admin/events/'.self::EVENT.'/meetings')->assertOk();
        $this->put('/admin/events/'.self::EVENT.'/meetings', [...$typed, 'allowDoubleBooking' => '1'])->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $page->assertSee('data-testid="doubleBooking"', false)->assertSee(self::WORDS)->assertSee('name="allowDoubleBooking" value="1"', false);
        $this->assertTrue(((array) $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/meetings')[1]['body'])['allowDoubleBooking'] ?? null);
    }

    public function test_repeats_that_clash_come_back_to_the_repeat_form_whose_save_anyway_makes_them(): void
    {
        $this->holding(PermissionKey::EventsEventManage, PermissionKey::EventsEventViewAll);
        $this->api->answer('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 409, self::refused('areaClash', self::WORDS, ['recurrence' => self::WORDS]));
        $this->api->answer('POST', '/api/v1/events/'.self::EVENT.'/repeats', 201, ['items' => [self::managed()]]);

        $typed = ['repeat' => 'weekly', 'recurrence' => ['count' => '2'], 'ends' => 'after'];
        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => self::KEY, ...$typed])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT.'/repeats/new');
        $page = $this->get('/admin/events/'.self::EVENT.'/repeats/new')->assertOk();
        $key = [];
        preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $key);
        $this->post('/admin/events/'.self::EVENT.'/repeats', ['idempotencyKey' => $key[1] ?? '', ...$typed, 'allowDoubleBooking' => '1'])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $page->assertSee(self::WORDS)->assertSee('action="http://localhost/admin/events/'.self::EVENT.'/repeats"', false)->assertSee('data-testid="saveAnyway">Save anyway</button>', false);
        $this->assertMatchesRegularExpression('/name="recurrence\[count\]" value="2"/', (string) $page->getContent(), 'What was typed is kept.');
        $this->assertNotSame(self::KEY, $key[1] ?? self::KEY, 'Save anyway sends a key of its own.');
        $call = $this->api->callsTo('POST', '/api/v1/events/'.self::EVENT.'/repeats')[1];
        $weekday = strtoupper(substr((new \DateTimeImmutable(self::at('+2 days')))->setTimezone(new \DateTimeZone(self::ZONE))->format('D'), 0, 2));
        $this->assertSame(['recurrence' => ['frequency' => 'weekly', 'interval' => 1, 'byDay' => [$weekday], 'count' => 2], 'allowDoubleBooking' => true], $call['body']);
    }
}
