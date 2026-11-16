<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\EventBook;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;

/**
 * A room is held by every meeting of every event that is not canceled (docs/design.md EVT-25, EVT-26;
 * decision 8 of the plan): a save that overlaps another event's meeting in the room is refused with
 * `roomClash`, naming the other event and its time, and saves nothing; meetings that only touch pass; a
 * canceled event frees the room, a draft and a private event hold it, an event online or elsewhere holds
 * none, and an event moved within its own old time is not in its own way.
 */
final class RoomClashTest extends EventsTestCase
{
    public function test_the_same_room_at_overlapping_times_is_refused_naming_the_other_event_and_its_time_and_nothing_is_saved(): void
    {
        [, $as] = $this->admin();
        $room = $this->ground->room();
        $category = $this->ground->category();
        $this->events->event('First held', [$category], EventFixture::room($room), $this->at(3), ['registration' => EventRegistration::None]);
        $title = 'Clashing '.$this->unknownId()->value;

        $refused = $this->callOperation('POST', '/api/v1/events', ['title' => $title, 'categoryIds' => [$category->id], 'place' => ['type' => 'room', 'roomId' => $room->id], 'meetings' => [['startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 22))]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value]);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'roomClash')->assertJsonStructure(['error' => ['fields' => ['meetings']]]);
        $this->assertStringContainsString('First held', (string) $refused->json('error.message'));
        $this->assertStringContainsString($this->at(3)->format('Y-m-d H:i'), (string) $refused->json('error.message'));
        $this->assertSame(0, DB::table('events')->where('title', $title)->count());
    }

    public function test_meetings_that_only_touch_do_not_clash(): void
    {
        $room = $this->ground->room();
        $category = $this->ground->category();
        $this->events->event('Before', [$category], EventFixture::room($room), $this->at(3), ['registration' => EventRegistration::None]);

        $after = $this->make($room->id, $category->id, $this->at(3, 20), $this->at(3, 22));

        $this->assertNotInstanceOf(Refusal::class, $after);
    }

    public function test_a_canceled_event_frees_its_room_and_a_draft_holds_it(): void
    {
        $room = $this->ground->room();
        $category = $this->ground->category();
        $draft = $this->events->event('Draft holds', [$category], EventFixture::room($room), $this->at(3), publish: false);

        $this->assertSame('roomClash', $this->refusalCode($this->make($room->id, $category->id, $this->at(3, 19), $this->at(3, 21))));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($draft, 'Not run after all.'));
        $this->assertNotInstanceOf(Refusal::class, $this->make($room->id, $category->id, $this->at(3, 19), $this->at(3, 21)));
    }

    public function test_a_private_event_holds_its_room_against_a_class_at_that_time(): void
    {
        $room = $this->ground->room();
        $category = $this->ground->category();
        $course = $this->ground->membersCourse($this->money(0));
        $this->events->privateBooking($room, $category, $this->at(4));

        $this->expectExceptionMessage('Private booking');

        $this->events->membersClass($room, $category, $course, $this->at(4, 19));
    }

    public function test_an_event_online_or_elsewhere_holds_no_room(): void
    {
        $room = $this->ground->room();
        $category = $this->ground->category();
        $book = $this->app->make(EventBook::class);
        foreach ([new EventPlaceInput(EventPlaceType::Online, onlineLink: 'https://meet.example.org/a'), new EventPlaceInput(EventPlaceType::Elsewhere, words: 'A hall in town')] as $place) {
            $this->assertNotInstanceOf(Refusal::class, $book->create(new EventInput(['title', 'categoryIds'], title: 'Away', categoryIds: [$category->id]), null, $place, [new MeetingInput(null, $this->at(5), $this->at(5, 22))]));
        }

        $this->assertNotInstanceOf(Refusal::class, $this->make($room->id, $category->id, $this->at(5), $this->at(5, 22)));
    }

    public function test_an_event_moved_within_its_own_old_time_passes_and_one_moved_onto_another_is_refused(): void
    {
        [, $as] = $this->admin();
        $room = $this->ground->room();
        $category = $this->ground->category();
        $event = $this->events->event('Long', [$category], EventFixture::room($room), $this->at(6, 10), ['registration' => EventRegistration::None], 480, publish: false);
        $this->events->event('Next door', [$category], EventFixture::room($room), $this->at(7, 10), ['registration' => EventRegistration::None], 120, publish: false);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $path = '/api/v1/events/'.$event->public_id.'/meetings';

        $this->callOperation('PUT', $path, ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(6, 12)), 'endsAt' => self::iso($this->at(6, 14))]], 'place' => ['type' => 'room', 'roomId' => $room->id]], $as)
            ->assertStatus(200)->assertJsonPath('event.meetings.0.id', $meeting->public_id)->assertJsonPath('event.meetings.0.startsAt', self::iso($this->at(6, 12)));
        $this->callOperation('PUT', $path, ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(7, 11)), 'endsAt' => self::iso($this->at(7, 13))]], 'place' => ['type' => 'room', 'roomId' => $room->id]], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'roomClash');

        $this->assertSame(self::iso($this->at(6, 12)), self::iso($this->stored(EventMeeting::class)->whereKey($meeting->id)->sole()->starts_at));
    }

    public function test_a_retired_room_is_offered_to_no_new_event_and_stays_on_the_event_that_holds_it(): void
    {
        [, $as] = $this->admin();
        $retired = $this->ground->room('Room two', retired: true);
        $category = $this->ground->category();

        $this->callOperation('POST', '/api/v1/events', ['title' => 'In a retired room', 'categoryIds' => [$category->id], 'place' => ['type' => 'room', 'roomId' => $retired->id]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['place.roomId']]]);
        $this->callOperation('POST', '/api/v1/events', ['title' => 'In a retired category', 'categoryIds' => [$this->ground->category('Old', retired: true)->id]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['categoryIds']]]);
    }

    /**
     * A draft in a room made through the part.
     *
     * @param  string  $roomId  The room.
     * @param  string  $categoryId  Its category.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  \DateTimeImmutable  $end  Its end.
     */
    private function make(string $roomId, string $categoryId, \DateTimeImmutable $start, \DateTimeImmutable $end): Event|Refusal
    {
        return $this->app->make(EventBook::class)->create(
            new EventInput(['title', 'categoryIds'], title: 'Wanted', categoryIds: [$categoryId]),
            null,
            new EventPlaceInput(EventPlaceType::Room, roomId: $roomId),
            [new MeetingInput(null, $start, $end)],
        );
    }

    /**
     * The code of a refusal; fails the test for anything else.
     *
     * @param  Event|Refusal  $answer  The answer.
     */
    private function refusalCode(Event|Refusal $answer): string
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->code->value;
    }
}
