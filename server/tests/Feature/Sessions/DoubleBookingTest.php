<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Sessions\SessionRegistration;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;

/**
 * A double booking of an area is warned of and never refused (docs/design.md EVT-25): a save that would
 * put two sessions in one area at the same time is answered `areaClash` as before, and saved as it is when
 * the caller sends `allowDoubleBooking`, after which both sessions hold the area. The same holds for moving
 * a session and for repeating one, and the field with no clash saves as any save does.
 */
final class DoubleBookingTest extends SessionsTestCase
{
    public function test_a_new_event_that_clashes_is_saved_with_the_field_and_both_events_then_hold_the_area(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $this->sessions->event('First held', [$category], SessionFixture::area($area), $this->at(3), ['registration' => SessionRegistration::None]);
        $title = 'Double booked '.$this->unknownId()->value;
        $program = $this->sessions->eventProgram($title, [$category]);
        $path = '/api/v1/programs/'.$program->public_id.'/sessions';
        $body = ['place' => ['type' => 'area'], 'startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 22)), 'areas' => [['areaId' => $area->id]]];

        $this->callOperationFromRead('POST', $path, $body, [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->callOperationFromRead('POST', $path, [...$body, 'allowDoubleBooking' => true], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('title', $title)->assertJsonPath('place.area.id', $area->id);

        $this->assertSame(1, DB::table('sessions')->where('program_id', $program->id)->count());
        $this->callOperationFromRead('POST', $path, [...$body, 'startsAt' => self::iso($this->at(3, 21)), 'endsAt' => self::iso($this->at(3, 23)), 'areas' => [['areaId' => $area->id]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonPath('error.fields.areas', fn (string $words): bool => str_contains($words, $title));
    }

    public function test_an_event_moved_onto_another_is_saved_with_the_field(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $session = $this->sessions->event('Moving', [$category], SessionFixture::area($area), $this->at(6, 10), ['registration' => SessionRegistration::None], publish: false);
        $this->sessions->event('Already there', [$category], SessionFixture::area($area), $this->at(7, 10), ['registration' => SessionRegistration::None], publish: false);
        $body = ['startsAt' => self::iso($this->at(7, 11)), 'endsAt' => self::iso($this->at(7, 13)), 'areas' => [['areaId' => $area->id]], 'place' => ['type' => 'area']];
        $path = '/api/v1/sessions/'.$session->public_id;

        $this->callOperationFromRead('PATCH', $path, $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->callOperationFromRead('PATCH', $path, [...$body, 'allowDoubleBooking' => true], $as)
            ->assertStatus(200)->assertJsonPath('startsAt', self::iso($this->at(7, 11)));

        $this->assertSame(self::iso($this->at(7, 11)), self::iso($this->fresh($session)->starts_at));
    }

    public function test_repeats_that_clash_are_made_with_the_field(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $night = $this->sessions->event('Weekly', [$category], SessionFixture::area($area), $this->at(2), ['registration' => SessionRegistration::None]);
        $this->sessions->event('In the way', [$category], SessionFixture::area($area), $this->at(16, 19), ['registration' => SessionRegistration::None]);
        $path = '/api/v1/sessions/'.$night->public_id.'/repeat';
        $body = ['recurrence' => ['frequency' => 'weekly', 'count' => 5]];

        $this->callOperationFromRead('POST', $path, $body, [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->callOperationFromRead('POST', $path, [...$body, 'allowDoubleBooking' => true], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonCount(4, 'items');

        $this->assertSame(4, DB::table('sessions')->where('first_of_run_session_id', $night->id)->count());
    }

    public function test_the_field_with_no_clash_saves_as_any_save_does(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();

        $program = $this->sessions->eventProgram('Alone', [$category]);

        $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->public_id.'/sessions', ['place' => ['type' => 'area'], 'startsAt' => self::iso($this->at(4, 19)), 'endsAt' => self::iso($this->at(4, 21)), 'areas' => [['areaId' => $area->id]], 'allowDoubleBooking' => true], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('place.area.id', $area->id)->assertJsonPath('startsAt', self::iso($this->at(4, 19)));
    }
}
