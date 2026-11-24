<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\Registrations\Registration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * A missed class as its registrant reads it on the calendar (docs/design.md EVT-21, EVT-22): the event's
 * `yours` answers the caller's own no-show as the registration's own read does, with until when it may be
 * appealed and the appeal on file; it answers none for an event attended, one not registered for and
 * another person's no-show; and a page of the calendar reads as many statements for one no-show as for
 * several, outside the permission asked of each no-show as its answer is written.
 *
 * Its longer test takes seconds, so it is in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class NoShowOnTheCalendarTest extends NoShowAppealsTestCase
{
    public function test_an_events_yours_answers_the_callers_own_no_show_with_until_when_it_may_be_appealed_and_the_appeal_on_file(): void
    {
        [$person, $missed] = $this->missedOne();
        [, $own] = $this->signedIn(person: $person);
        $path = '/api/v1/events/'.$this->eventOf($missed)->public_id;

        $read = $this->callOperation('GET', $path, headers: $own)->assertStatus(200);

        $this->assertSame(['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appeal' => null], ApiTestCase::withoutTags(array_diff_key((array) $read->json('yours.registration.noShow'), ['appealUntil' => true])));
        $this->assertSame($this->callOperation('GET', '/api/v1/eventRegistrations/'.$missed->public_id, headers: $own)->assertStatus(200)->json('noShow.appealUntil'), $read->json('yours.registration.noShow.appealUntil'), 'It is the registration\'s own no-show.');
        $this->assertIsString($read->json('yours.registration.noShow.appealUntil'));
        $appealId = $this->appeal($missed, $own)->assertStatus(201)->json('id');

        $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertJsonPath('yours.registration.noShow.appeal', ['id' => $appealId, 'status' => 'pending']);
    }

    public function test_an_events_yours_answers_no_no_show_for_an_event_attended_one_not_registered_for_or_another_persons_no_show(): void
    {
        $person = $this->member();
        $came = $this->aClass(4);
        $attended = $this->registered($came, $person);
        $meeting = $this->meetings($came)[0];
        $this->travelTo($meeting->starts_at);
        $this->checkIn($came, $attended, $meeting, $this->admin())->assertStatus(201);
        $this->submit($came);
        [, $missed] = $this->missedOne();
        [, $own] = $this->signedIn(person: $person);

        $this->callOperation('GET', '/api/v1/events/'.$came->public_id, headers: $own)->assertStatus(200)->assertJsonPath('yours.registration.id', $attended->public_id)->assertJsonPath('yours.registration.noShow', null);
        $this->callOperation('GET', '/api/v1/events/'.$this->eventOf($missed)->public_id, headers: $own)->assertStatus(200)->assertJsonPath('yours.registration', null);
        $this->callOperation('GET', '/api/v1/events/'.$this->aClass(9)->public_id, headers: $own)->assertStatus(200)->assertJsonPath('yours.registration', null);
    }

    #[Group('slow')]
    public function test_a_page_of_the_calendar_reads_as_many_statements_for_one_no_show_as_for_several_and_no_more_for_none(): void
    {
        $from = CarbonImmutable::now()->utc()->subDay()->format('Y-m-d');
        $classes = array_map(fn (int $day): Event => $this->aClass($day), [3, 10, 17]);
        $none = $this->member();
        $one = $this->member();
        $all = $this->member();
        $attending = [];
        $everyMeeting = [];
        foreach ($classes as $class) {
            $everyMeeting[$class->id] = $this->registered($class, $none);
            $attending[$class->id] = $this->registered($class, $one);
            $this->registered($class, $all);
        }
        unset($attending[$classes[0]->id]);
        foreach ($classes as $class) {
            $meeting = $this->meetings($class)[0];
            $this->travelTo($meeting->starts_at);
            $this->checkIn($class, $everyMeeting[$class->id], $meeting, $this->admin())->assertStatus(201);
            if (isset($attending[$class->id])) {
                $this->checkIn($class, $attending[$class->id], $meeting, $this->admin())->assertStatus(201);
            }
            $this->submit($class);
        }
        $query = 'from='.$from.'&until='.CarbonImmutable::now()->utc()->addDays(30)->format('Y-m-d').'&categoryId='.$this->category->id;

        $costs = [];
        foreach ([[$none, 0], [$one, 1], [$all, 3]] as [$person, $noShows]) {
            $costs[] = $this->statementsOf($query, $this->signedIn(person: $person)[1], $noShows);
        }

        $this->assertSame($costs[1], $costs[2], 'One no-show and three cost the same.');
        $this->assertLessThanOrEqual($costs[1], $costs[0], 'A page with no no-show reads no more: the no-shows\' own reads are left out when there are none.');
    }

    /**
     * The event a registration is for.
     *
     * @param  Registration  $registration  The registration.
     */
    private function eventOf(Registration $registration): Event
    {
        return $this->stored(Event::class)->whereKey($registration->event_id)->sole();
    }

    /**
     * How many statements one read of the calendar makes, after the same read once before, so that what
     * a first read keeps is not counted; the read answers each of the caller's no-shows.
     *
     * @param  string  $query  The calendar's query.
     * @param  array<string, string>  $headers  The header that names the caller.
     * @param  int  $noShows  How many of the page's events the caller missed.
     */
    private function statementsOf(string $query, array $headers, int $noShows): int
    {
        $this->callOperation('GET', '/api/v1/events?'.$query, headers: $headers)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read = $this->callOperation('GET', '/api/v1/events?'.$query, headers: $headers)->assertStatus(200)->assertJsonCount(3, 'items');
            $count = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount($noShows, array_filter((array) $read->json('items'), static fn (mixed $item): bool => is_array($item) && is_array($item['yours']['registration']['noShow'] ?? null)), 'The read answers each no-show.');

        return $count;
    }
}
