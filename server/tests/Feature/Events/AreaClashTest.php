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
use Database\Fixtures\AreaFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;

/**
 * An area is held by every meeting of every event that is not canceled (docs/design.md EVT-25, EVT-26,
 * R396, R397, D305; decision 8 of the plan): a save that overlaps another event's meeting in the same area
 * is refused with `areaClash`, naming the other event and its time, and saves nothing; an event in an area
 * and one in an area inside it, or above it, do not clash; meetings that only touch pass; a canceled event
 * frees the area, a draft and a private event hold it, an event online or elsewhere holds none, an event
 * moved within its own old time is not in its own way, and a retired area is offered to no new event and
 * stays on the events that name it.
 */
final class AreaClashTest extends EventsTestCase
{
    /** Makes an area inside another, and retires one. */
    private AreaFixture $areaFixture;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->areaFixture = $this->app->make(AreaFixture::class);
    }

    public function test_the_same_area_at_overlapping_times_is_refused_naming_the_other_event_and_its_time_and_nothing_is_saved(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $this->events->event('First held', [$category], EventFixture::area($area), $this->at(3), ['registration' => EventRegistration::None]);
        $title = 'Clashing '.$this->unknownId()->value;

        $refused = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => $title, 'categoryIds' => [$category->id], 'place' => ['type' => 'area', 'areaId' => $area->id], 'meetings' => [['startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 22))]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value]);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonStructure(['error' => ['fields' => ['meetings']]]);
        $this->assertStringContainsString('First held', (string) $refused->json('error.message'));
        $this->assertStringContainsString($this->at(3)->format('Y-m-d H:i'), (string) $refused->json('error.message'));
        $this->assertSame(0, DB::table('events')->where('title', $title)->count());
    }

    public function test_meetings_that_only_touch_do_not_clash(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $this->events->event('Before', [$category], EventFixture::area($area), $this->at(3), ['registration' => EventRegistration::None]);

        $after = $this->make($area->id, $category->id, $this->at(3, 20), $this->at(3, 22));

        $this->assertNotInstanceOf(Refusal::class, $after);
    }

    public function test_a_canceled_event_frees_its_area_and_a_draft_holds_it(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $draft = $this->events->event('Draft holds', [$category], EventFixture::area($area), $this->at(3), publish: false);

        $this->assertSame('areaClash', $this->refusalCode($this->make($area->id, $category->id, $this->at(3, 19), $this->at(3, 21))));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($draft, 'Not run after all.'));
        $this->assertNotInstanceOf(Refusal::class, $this->make($area->id, $category->id, $this->at(3, 19), $this->at(3, 21)));
    }

    public function test_a_private_event_holds_its_area_against_a_class_at_that_time(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $course = $this->ground->membersCourse($this->money(0));
        $this->events->privateBooking($area, $category, $this->at(4));

        $this->expectExceptionMessage('Private booking');

        $this->events->membersClass($area, $category, $course, $this->at(4, 19));
    }

    public function test_an_event_online_or_elsewhere_holds_no_area(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $book = $this->app->make(EventBook::class);
        foreach ([new EventPlaceInput(EventPlaceType::Online, onlineLink: 'https://meet.example.org/a'), new EventPlaceInput(EventPlaceType::Elsewhere, words: 'A hall in town')] as $place) {
            $this->assertNotInstanceOf(Refusal::class, $book->create(new EventInput(['title', 'categoryIds'], title: 'Away', categoryIds: [$category->id]), null, $place, [new MeetingInput(null, $this->at(5), $this->at(5, 22))]));
        }

        $this->assertNotInstanceOf(Refusal::class, $this->make($area->id, $category->id, $this->at(5), $this->at(5, 22)));
    }

    public function test_an_event_moved_within_its_own_old_time_passes_and_one_moved_onto_another_is_refused(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $event = $this->events->event('Long', [$category], EventFixture::area($area), $this->at(6, 10), ['registration' => EventRegistration::None], 480, publish: false);
        $this->events->event('Next door', [$category], EventFixture::area($area), $this->at(7, 10), ['registration' => EventRegistration::None], 120, publish: false);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $path = '/api/v1/events/'.$event->public_id.'/meetings';

        $this->callOperationFromRead('PUT', $path, ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(6, 12)), 'endsAt' => self::iso($this->at(6, 14))]], 'place' => ['type' => 'area', 'areaId' => $area->id]], $as)
            ->assertStatus(200)->assertJsonPath('meetings.0.id', $meeting->public_id)->assertJsonPath('meetings.0.startsAt', self::iso($this->at(6, 12)));
        $this->callOperationFromRead('PUT', $path, ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(7, 11)), 'endsAt' => self::iso($this->at(7, 13))]], 'place' => ['type' => 'area', 'areaId' => $area->id]], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash');

        $this->assertSame(self::iso($this->at(6, 12)), self::iso($this->stored(EventMeeting::class)->whereKey($meeting->id)->sole()->starts_at));
    }

    public function test_a_retired_area_is_offered_to_no_new_event(): void
    {
        [, $as] = $this->admin();
        $retired = $this->ground->area('Area two', retired: true);
        $category = $this->ground->category();

        $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'In a retired area', 'categoryIds' => [$category->id], 'place' => ['type' => 'area', 'areaId' => $retired->id]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['place.areaId']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'In a retired category', 'categoryIds' => [$this->ground->category('Old', retired: true)->id]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['categoryIds.0']]]);
    }

    public function test_an_event_in_an_area_and_one_in_an_area_inside_it_do_not_clash_either_way(): void
    {
        $building = $this->ground->area('Building');
        $shop = $this->areaFixture->area('Shop', $building);
        $category = $this->ground->category();
        $this->events->event('In the building', [$category], EventFixture::area($building), $this->at(3), ['registration' => EventRegistration::None]);
        $this->events->event('In the shop', [$category], EventFixture::area($shop), $this->at(4), ['registration' => EventRegistration::None]);

        $this->assertNotInstanceOf(Refusal::class, $this->make($shop->id, $category->id, $this->at(3, 19), $this->at(3, 21)), 'An event in the building does not hold a shop inside it.');
        $this->assertNotInstanceOf(Refusal::class, $this->make($building->id, $category->id, $this->at(4, 19), $this->at(4, 21)), 'An event in a shop does not hold the building it is in.');
        $this->assertSame('areaClash', $this->refusalCode($this->make($shop->id, $category->id, $this->at(4, 19), $this->at(4, 21))));
    }

    public function test_an_area_retired_while_events_name_it_stays_on_them_and_is_still_held(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $event = $this->events->event('Kept', [$category], EventFixture::area($area), $this->at(6, 10), ['registration' => EventRegistration::None], 120, publish: false);
        $other = $this->events->event('Also kept', [$category], EventFixture::area($area), $this->at(7, 10), ['registration' => EventRegistration::None], 120, publish: false);
        $this->areaFixture->retireStillNamed($area);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $otherMeeting = $this->stored(EventMeeting::class)->where('event_id', $other->id)->sole();
        $place = ['type' => 'area', 'areaId' => $area->id];

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(6, 12)), 'endsAt' => self::iso($this->at(6, 14))]], 'place' => $place], $as)
            ->assertStatus(200)->assertJsonPath('place.area.id', $area->id)->assertJsonPath('place.area.name', $area->name);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$other->public_id.'/meetings', ['meetings' => [['id' => $otherMeeting->public_id, 'startsAt' => self::iso($this->at(6, 13)), 'endsAt' => self::iso($this->at(6, 15))]], 'place' => $place], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
    }

    /**
     * A draft in an area made through the part.
     *
     * @param  string  $areaId  The area.
     * @param  string  $categoryId  Its category.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  \DateTimeImmutable  $end  Its end.
     */
    private function make(string $areaId, string $categoryId, \DateTimeImmutable $start, \DateTimeImmutable $end): Event|Refusal
    {
        return $this->app->make(EventBook::class)->create(
            new EventInput(['title', 'categoryIds'], title: 'Wanted', categoryIds: [$categoryId]),
            null,
            new EventPlaceInput(EventPlaceType::Area, areaId: $areaId),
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
