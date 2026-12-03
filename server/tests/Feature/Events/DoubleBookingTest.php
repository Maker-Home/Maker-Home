<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Events\EventRegistration;
use App\Models\Events\EventMeeting;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;

/**
 * A double booking of an area is warned of and never refused (docs/design.md EVT-25): a save that would
 * put two events in one area at the same time is answered `areaClash` as before, and saved as it is when
 * the caller sends `allowDoubleBooking`, after which both events hold the area. The same holds for giving
 * an event its meetings and for repeating one, and the field with no clash saves as any save does.
 */
final class DoubleBookingTest extends EventsTestCase
{
    public function test_a_new_event_that_clashes_is_saved_with_the_field_and_both_events_then_hold_the_area(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $this->events->event('First held', [$category], EventFixture::area($area), $this->at(3), ['registration' => EventRegistration::None]);
        $title = 'Double booked '.$this->unknownId()->value;
        $body = ['title' => $title, 'categoryIds' => [$category->id], 'place' => ['type' => 'area'], 'meetings' => [['startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 22)), 'areas' => [['areaId' => $area->id]]]]];

        $this->callOperationFromRead('POST', '/api/v1/events', $body, [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'allowDoubleBooking' => true], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('title', $title)->assertJsonPath('place.area.id', $area->id);

        $this->assertSame(1, DB::table('events')->where('title', $title)->count());
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'title' => 'Third', 'meetings' => [['startsAt' => self::iso($this->at(3, 21)), 'endsAt' => self::iso($this->at(3, 23)), 'areas' => [['areaId' => $area->id]]]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonPath('error.fields.meetings', fn (string $words): bool => str_contains($words, $title));
    }

    public function test_meetings_moved_onto_another_event_are_saved_with_the_field(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $event = $this->events->event('Moving', [$category], EventFixture::area($area), $this->at(6, 10), ['registration' => EventRegistration::None], publish: false);
        $this->events->event('Already there', [$category], EventFixture::area($area), $this->at(7, 10), ['registration' => EventRegistration::None], publish: false);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $body = ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(7, 11)), 'endsAt' => self::iso($this->at(7, 13)), 'areas' => [['areaId' => $area->id]]]], 'place' => ['type' => 'area']];
        $path = '/api/v1/events/'.$event->public_id.'/meetings';

        $this->callOperationFromRead('PUT', $path, $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->callOperationFromRead('PUT', $path, [...$body, 'allowDoubleBooking' => true], $as)
            ->assertStatus(200)->assertJsonPath('meetings.0.startsAt', self::iso($this->at(7, 11)));

        $this->assertSame(self::iso($this->at(7, 11)), self::iso($this->stored(EventMeeting::class)->whereKey($meeting->id)->sole()->starts_at));
    }

    public function test_repeats_that_clash_are_made_with_the_field(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $night = $this->events->event('Weekly', [$category], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None]);
        $this->events->event('In the way', [$category], EventFixture::area($area), $this->at(16, 19), ['registration' => EventRegistration::None]);
        $path = '/api/v1/events/'.$night->public_id.'/repeat';
        $body = ['recurrence' => ['frequency' => 'weekly', 'count' => 5]];

        $this->callOperationFromRead('POST', $path, $body, [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->callOperationFromRead('POST', $path, [...$body, 'allowDoubleBooking' => true], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonCount(4, 'items');

        $this->assertSame(4, DB::table('events')->where('first_of_run_event_id', $night->id)->count());
    }

    public function test_the_field_with_no_clash_saves_as_any_save_does(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();

        $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'Alone', 'categoryIds' => [$category->id], 'place' => ['type' => 'area'], 'meetings' => [['startsAt' => self::iso($this->at(4, 19)), 'endsAt' => self::iso($this->at(4, 21)), 'areas' => [['areaId' => $area->id]]]], 'allowDoubleBooking' => true], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('place.area.id', $area->id)->assertJsonPath('meetings.0.startsAt', self::iso($this->at(4, 19)));
    }
}
