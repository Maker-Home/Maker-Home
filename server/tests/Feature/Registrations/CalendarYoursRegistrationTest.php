<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Events\Event;
use App\Models\Registrations\Registration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * An event's `yours` carries the registration its caller holds, as the registration's own read gives it to
 * them, with the read's tag (docs/design.md EVT-3, API-26): a client cancels from the event's page with no read
 * of the registration, and a page of the calendar builds the registrations it carries together, so a page of
 * one registration costs as much as a page of several.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class CalendarYoursRegistrationTest extends RegistrationsTestCase
{
    /** How a lookup of one person begins, as the permission function makes it for each record it is asked of. */
    private const string PERSON_LOOKUP = 'select * from "people" where';

    public function test_yours_carries_the_registration_with_its_reads_tag_and_a_page_costs_the_same_for_one_as_for_several(): void
    {
        $classes = array_map(fn (int $hours): Event => $this->events->membersClass($this->ground->area(), $this->category, $this->ground->membersCourse($this->money(0), 4), CarbonImmutable::now()->addHours($hours)->startOfHour()->toDateTimeImmutable()), [30, 54, 78]);
        $person = $this->member();
        $held = array_map(fn (Event $class): Registration => $this->registrations->registered($class, $person)->registrations[0], $classes);
        $this->work();
        [, $as] = $this->signedIn(person: $person);
        $query = 'from='.CarbonImmutable::now()->utc()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(5)->format('Y-m-d').'&categoryId='.$this->category->id;

        $this->assertSame($this->statementsOf($query.'&limit=1', $as, 1), $this->statementsOf($query.'&limit=3', $as, 3), 'A page of one registration and one of three cost the same.');

        $items = (array) $this->callOperation('GET', '/api/v1/events?'.$query, headers: $as)->assertStatus(200)->json('items');
        $byEvent = array_column(array_map(static fn (mixed $item): array => is_array($item) ? $item : [], $items), 'yours', 'id');
        foreach ($held as $index => $registration) {
            $read = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200);
            $yours = $byEvent[$classes[$index]->public_id] ?? null;
            $this->assertIsArray($yours);
            $this->assertSame([$registration->public_id, (string) $read->headers->get('ETag')], [$yours['registration']['id'] ?? null, $yours['registration']['etag'] ?? null], 'It carries the read\'s tag.');
        }

        $this->callOperation('POST', '/api/v1/eventRegistrations/'.$held[1]->public_id.'/cancellation', [], [...$as, 'If-Match' => (string) $byEvent[$classes[1]->public_id]['registration']['etag']])
            ->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
    }

    /**
     * How many statements one read of a page of the calendar makes, after the same read once before, so that
     * what a first read keeps is not counted, leaving out the lookups of one person that the answer's writer
     * makes for each record whose fields are shown by a permission.
     *
     * @param  string  $query  The calendar's query.
     * @param  array<string, string>  $headers  The header that names the caller.
     * @param  int  $registrations  How many events the page holds, each with a registration of the caller's.
     */
    private function statementsOf(string $query, array $headers, int $registrations): int
    {
        $this->callOperation('GET', '/api/v1/events?'.$query, headers: $headers)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read = $this->callOperation('GET', '/api/v1/events?'.$query, headers: $headers)->assertStatus(200)->assertJsonCount($registrations, 'items');
            $count = count(array_filter(DB::getQueryLog(), static fn (array $entry): bool => ! str_starts_with((string) $entry['query'], self::PERSON_LOOKUP)));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount($registrations, array_filter((array) $read->json('items'), static fn (mixed $item): bool => is_array($item) && is_array($item['yours']['registration'] ?? null)), 'The page carries each registration.');

        return $count;
    }
}
