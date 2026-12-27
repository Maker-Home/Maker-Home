<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRepository;
use App\Support\Contract\AtMost;
use App\Support\Refusal;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionTimesInput;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;

/**
 * An area is held by every session that is not canceled that books it, for its part or the whole session: a save that
 * overlaps another session's span in the same area is refused with `areaClash` naming the other, areas inside one
 * another do not clash, a canceled session frees the area, and a retired area is offered to no new session (EVT-25,
 * EVT-26).
 */
final class AreaClashTest extends SessionsTestCase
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
        $this->sessions->event('First held', [$category], SessionFixture::area($area), $this->at(3), ['registration' => SessionRegistration::None]);
        $title = 'Clashing '.$this->unknownId()->value;

        $program = $this->eventProgram($title, [$category->id]);

        $refused = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['place' => ['type' => 'area'], 'startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 22)), 'areas' => [['areaId' => $area->id]]], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()]);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonStructure(['error' => ['fields' => ['areas']]]);
        $this->assertStringContainsString('First held', (string) $refused->json('error.message'));
        $this->assertStringContainsString($this->at(3)->format('Y-m-d H:i'), (string) $refused->json('error.message'));
        $this->assertSame(0, DB::table('sessions')->where('program_id', $program->key)->count());
    }

    public function test_more_areas_than_the_most_in_a_record_are_refused_and_nothing_is_saved(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $program = $this->eventProgram('Many areas '.$this->unknownId()->value, [$this->ground->category()->id]);
        $areas = array_fill(0, AtMost::MOST_IN_RECORD + 1, ['areaId' => $area->id]);

        $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['place' => ['type' => 'area'], 'startsAt' => self::iso($this->at(4, 19)), 'endsAt' => self::iso($this->at(4, 22)), 'areas' => $areas], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['areas']]]);
        $this->assertSame(0, DB::table('sessions')->where('program_id', $program->key)->count());
    }

    public function test_events_that_only_touch_do_not_clash(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $this->sessions->event('Before', [$category], SessionFixture::area($area), $this->at(3), ['registration' => SessionRegistration::None]);

        $after = $this->make($area->id, $category->id, $this->at(3, 20), $this->at(3, 22));

        $this->assertNotInstanceOf(Refusal::class, $after);
    }

    public function test_a_canceled_event_frees_its_area_and_a_draft_holds_it(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $draft = $this->sessions->event('Draft holds', [$category], SessionFixture::area($area), $this->at(3), publish: false);

        $this->assertSame('areaClash', $this->refusalCode($this->make($area->id, $category->id, $this->at(3, 19), $this->at(3, 21))));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($draft, 'Not run after all.'));
        $this->assertNotInstanceOf(Refusal::class, $this->make($area->id, $category->id, $this->at(3, 19), $this->at(3, 21)));
    }

    public function test_a_private_event_holds_its_area_against_a_class_at_that_time(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $program = $this->ground->membersProgram($this->money(0));
        $this->sessions->privateBooking($area, $category, $this->at(4));

        $this->expectExceptionMessage('Private booking');

        $this->sessions->membersClass($area, $category, $program, $this->at(4, 19));
    }

    public function test_an_event_online_or_elsewhere_holds_no_area(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $book = $this->app->make(SessionRepository::class);
        foreach ([new SessionPlaceInput(SessionPlaceType::Online, onlineLink: 'https://meet.example.org/a'), new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'A hall in town')] as $place) {
            $this->assertNotInstanceOf(Refusal::class, $book->create($this->eventProgram('Away', [$category->id]), new SessionInput([]), null, $place, new SessionTimesInput($this->at(5), $this->at(5, 22))));
        }

        $this->assertNotInstanceOf(Refusal::class, $this->make($area->id, $category->id, $this->at(5), $this->at(5, 22)));
    }

    public function test_an_event_moved_within_its_own_old_time_passes_and_one_moved_onto_another_is_refused(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $session = $this->sessions->event('Long', [$category], SessionFixture::area($area), $this->at(6, 10), ['registration' => SessionRegistration::None], 480, publish: false);
        $this->sessions->event('Next door', [$category], SessionFixture::area($area), $this->at(7, 10), ['registration' => SessionRegistration::None], 120, publish: false);
        $path = '/api/v1/sessions/'.$session->public_id;

        $this->callOperationFromRead('PATCH', $path, ['startsAt' => self::iso($this->at(6, 12)), 'endsAt' => self::iso($this->at(6, 14)), 'areas' => [['areaId' => $area->id]], 'place' => ['type' => 'area']], $as)
            ->assertStatus(200)->assertJsonPath('startsAt', self::iso($this->at(6, 12)));
        $this->callOperationFromRead('PATCH', $path, ['startsAt' => self::iso($this->at(7, 11)), 'endsAt' => self::iso($this->at(7, 13)), 'areas' => [['areaId' => $area->id]], 'place' => ['type' => 'area']], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash');

        $this->assertSame(self::iso($this->at(6, 12)), self::iso($this->fresh($session)->starts_at));
    }

    public function test_a_retired_area_is_offered_to_no_new_event(): void
    {
        [, $as] = $this->admin();
        $retired = $this->ground->area('Area two', retired: true);
        $category = $this->ground->category();

        $this->callOperationFromRead('POST', $this->sessionsOf('In a retired area', [$category->id]), ['place' => ['type' => 'area'], 'startsAt' => self::iso($this->at(6, 12)), 'endsAt' => self::iso($this->at(6, 14)), 'areas' => [['areaId' => $retired->id]]], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['areas.0.areaId']]]);
        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'In a retired category', 'categoryIds' => [$this->ground->category('Old', retired: true)->id]], [...$as, 'Idempotency-Key' => 'program-'.self::idempotencyKey()])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['categoryIds']]]);
    }

    public function test_an_event_in_an_area_and_one_in_an_area_inside_it_do_not_clash_either_way(): void
    {
        $building = $this->ground->area('Building');
        $shop = $this->areaFixture->area('Shop', $building);
        $category = $this->ground->category();
        $this->sessions->event('In the building', [$category], SessionFixture::area($building), $this->at(3), ['registration' => SessionRegistration::None]);
        $this->sessions->event('In the shop', [$category], SessionFixture::area($shop), $this->at(4), ['registration' => SessionRegistration::None]);

        $this->assertNotInstanceOf(Refusal::class, $this->make($shop->id, $category->id, $this->at(3, 19), $this->at(3, 21)), 'An event in the building does not hold a shop inside it.');
        $this->assertNotInstanceOf(Refusal::class, $this->make($building->id, $category->id, $this->at(4, 19), $this->at(4, 21)), 'An event in a shop does not hold the building it is in.');
        $this->assertSame('areaClash', $this->refusalCode($this->make($shop->id, $category->id, $this->at(4, 19), $this->at(4, 21))));
    }

    public function test_an_area_retired_while_events_name_it_stays_on_them_and_is_still_held(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $session = $this->sessions->event('Kept', [$category], SessionFixture::area($area), $this->at(6, 10), ['registration' => SessionRegistration::None], 120, publish: false);
        $other = $this->sessions->event('Also kept', [$category], SessionFixture::area($area), $this->at(7, 10), ['registration' => SessionRegistration::None], 120, publish: false);
        $this->areaFixture->retireStillNamed($area);
        $place = ['type' => 'area'];
        $in = [['areaId' => $area->id]];

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['startsAt' => self::iso($this->at(6, 12)), 'endsAt' => self::iso($this->at(6, 14)), 'areas' => $in, 'place' => $place], $as)
            ->assertStatus(200)->assertJsonPath('place.area.id', $area->id)->assertJsonPath('place.area.name', $area->name);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$other->public_id, ['startsAt' => self::iso($this->at(6, 13)), 'endsAt' => self::iso($this->at(6, 15)), 'areas' => $in, 'place' => $place], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
    }

    public function test_two_areas_each_held_for_its_part_leave_the_classroom_free_after_its_hour(): void
    {
        [, $as] = $this->admin();
        $classroom = $this->ground->area('Classroom');
        $shop = $this->ground->area('Wood shop');
        $category = $this->ground->category();
        $made = $this->callOperationFromRead('POST', $this->sessionsOf('In two areas', [$category->id]), ['place' => ['type' => 'area'], 'startsAt' => self::iso($this->at(3, 18)), 'endsAt' => self::iso($this->at(3, 21)), 'areas' => [
            ['areaId' => $classroom->id, 'startsAt' => self::iso($this->at(3, 18)), 'endsAt' => self::iso($this->at(3, 19))],
            ['areaId' => $shop->id, 'startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 21))],
        ]], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])->assertStatus(201);

        $made->assertJsonPath('place.area.id', $classroom->id)
            ->assertJsonPath('areas.0.area.id', $classroom->id)->assertJsonPath('areas.0.endsAt', self::iso($this->at(3, 19)))
            ->assertJsonPath('areas.1.area.id', $shop->id)->assertJsonPath('areas.1.startsAt', self::iso($this->at(3, 19)));
        $this->assertNotInstanceOf(Refusal::class, $this->make($classroom->id, $category->id, $this->at(3, 19), $this->at(3, 21)), 'The classroom is free after its hour.');
        $this->assertSame('areaClash', $this->refusalCode($this->make($classroom->id, $category->id, $this->at(3, 18)->modify('+30 minutes'), $this->at(3, 19)->modify('+30 minutes'))), 'It is held for its hour.');
        $this->assertSame('areaClash', $this->refusalCode($this->make($shop->id, $category->id, $this->at(3, 20), $this->at(3, 22))), 'The shop is held for its part.');
    }

    public function test_an_area_named_twice_and_a_whole_event_row_are_saved_and_answered_with_null_times(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $made = $this->app->make(SessionRepository::class)->create($this->eventProgram('Twice', [$category->id]), new SessionInput([]), null, new SessionPlaceInput(SessionPlaceType::Area),
            new SessionTimesInput($this->at(4, 10), $this->at(4, 14), [new BookedAreaInput($area->id), new BookedAreaInput($area->id, $this->at(4, 11), $this->at(4, 12))]),
        );
        $this->assertInstanceOf(Session::class, $made);
        [, $as] = $this->admin();

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$made->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([[$area->id, null, null], [$area->id, self::iso($this->at(4, 11)), self::iso($this->at(4, 12))]], array_map(static fn (array $row): array => [$row['area']['id'], $row['startsAt'], $row['endsAt']], (array) $read->json('areas')));
    }

    public function test_a_part_outside_its_event_or_an_event_in_areas_with_none_named_is_refused(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $program = $this->eventProgram('Parts', [$category->id]);
        $path = '/api/v1/programs/'.$program->id.'/sessions';
        $body = fn (array $areas): array => ['place' => ['type' => 'area'], 'startsAt' => self::iso($this->at(3, 18)), 'endsAt' => self::iso($this->at(3, 20)), 'areas' => $areas];
        $key = fn (): array => [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()];

        $this->callOperationFromRead('POST', $path, $body([['areaId' => $area->id, 'startsAt' => self::iso($this->at(3, 19)), 'endsAt' => self::iso($this->at(3, 21))]]), $key())
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['areas.0.endsAt']]]);
        $this->callOperationFromRead('POST', $path, $body([['areaId' => $area->id, 'startsAt' => self::iso($this->at(3, 19))]]), $key())
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['areas.0.endsAt']]]);
        $this->callOperationFromRead('POST', $path, $body([]), $key())
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['areas']]]);
        $this->assertSame(0, DB::table('sessions')->where('program_id', $program->key)->count());
    }

    public function test_a_repeat_and_a_range_move_carry_each_event_s_areas_their_parts_moved_alike(): void
    {
        [, $as] = $this->admin();
        $classroom = $this->ground->area('Classroom');
        $shop = $this->ground->area('Wood shop');
        $category = $this->ground->category();
        $areas = fn (\DateTimeImmutable $start): array => [
            ['areaId' => $classroom->id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+1 hour'))],
            ['areaId' => $shop->id, 'startsAt' => self::iso($start->modify('+1 hour')), 'endsAt' => self::iso($start->modify('+3 hours'))],
        ];
        $start = $this->at(3, 18);
        $first = (string) $this->callOperationFromRead('POST', $this->sessionsOf('Run in two areas', [$category->id], ['registration' => SessionRegistration::None]), ['place' => ['type' => 'area'], 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+3 hours')), 'areas' => $areas($start)], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])->assertStatus(201)->json('id');
        $repeats = (array) $this->callOperationFromRead('POST', '/api/v1/sessions/'.$first.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.self::idempotencyKey()])->assertStatus(201)->json('items');
        $parts = fn (string $id): array => array_map(static fn (array $row): array => [$row['area']['id'], $row['startsAt'], $row['endsAt']], (array) $this->callOperation('GET', '/api/v1/sessions/'.$id, headers: $as)->assertStatus(200)->json('areas'));
        $later = $start->modify('+14 days');

        $this->assertSame([[$classroom->id, self::iso($later), self::iso($later->modify('+1 hour'))], [$shop->id, self::iso($later->modify('+1 hour')), self::iso($later->modify('+3 hours'))]], $parts((string) $repeats[1]['id']), 'A repeat copies the rows, its parts moved.');

        $moved = $start->modify('+1 hour');
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$first, ['startsAt' => self::iso($moved), 'endsAt' => self::iso($moved->modify('+3 hours')), 'areas' => $areas($moved), 'place' => ['type' => 'area'], 'range' => 'allSessions'], $as)->assertStatus(200);
        $laterMoved = $moved->modify('+14 days');

        $this->assertSame([[$classroom->id, self::iso($laterMoved), self::iso($laterMoved->modify('+1 hour'))], [$shop->id, self::iso($laterMoved->modify('+1 hour')), self::iso($laterMoved->modify('+3 hours'))]], $parts((string) $repeats[1]['id']), 'A range move moves each event\'s parts by its distance.');
    }

    /**
     * A draft in an area made through the part.
     *
     * @param  string  $areaId  The area.
     * @param  string  $categoryId  Its category.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  \DateTimeImmutable  $end  Its end.
     */
    private function make(string $areaId, string $categoryId, \DateTimeImmutable $start, \DateTimeImmutable $end): Session|Refusal
    {
        return $this->app->make(SessionRepository::class)->create(
            $this->eventProgram('Wanted', [$categoryId]),
            new SessionInput([]),
            null,
            new SessionPlaceInput(SessionPlaceType::Area),
            new SessionTimesInput($start, $end, [new BookedAreaInput($areaId)]),
        );
    }

    /**
     * The code of a refusal; fails the test for anything else.
     *
     * @param  Session|Refusal  $result  The answer.
     */
    private function refusalCode(Session|Refusal $result): string
    {
        $this->assertInstanceOf(Refusal::class, $result);

        return $result->code->value;
    }
}
