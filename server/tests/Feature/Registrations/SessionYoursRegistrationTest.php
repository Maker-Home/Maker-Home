<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * A session's `yours` carries the registration its caller holds, as the registration's own read gives it to
 * them, with the read's tag (docs/design.md EVT-3, API-26): a client cancels from the session's page with no read
 * of the registration, and a page of the calendar builds the registrations it carries together, so a page of
 * one registration costs as much as a page of several.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class SessionYoursRegistrationTest extends RegistrationsTestCase
{
    public function test_yours_carries_the_registration_with_its_reads_tag_and_a_page_costs_the_same_for_one_as_for_several(): void
    {
        $sessions = array_map(fn (int $hours): Session => $this->sessions->membersClass($this->ground->area(), $this->category, $this->ground->membersProgram($this->money(0), 4), CarbonImmutable::now()->addHours($hours)->startOfHour()->toDateTimeImmutable()), [30, 54, 78]);
        $person = $this->member();
        $held = array_map(fn (Session $session): Registration => $this->registrations->registered($session, $person)->registrations[0], $sessions);
        $this->work();
        [, $as] = $this->signedIn(person: $person);
        $query = 'from='.CarbonImmutable::now()->utc()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(5)->format('Y-m-d').'&categoryId='.$this->category->id;

        $this->assertSame($this->statementsOf($query.'&limit=1', $as, 1), $this->statementsOf($query.'&limit=3', $as, 3), 'A page of one registration and one of three cost the same.');

        $items = (array) $this->callOperation('GET', '/api/v1/sessions?'.$query, headers: $as)->assertStatus(200)->json('items');
        $bySession = array_column(array_map(static fn (mixed $item): array => is_array($item) ? $item : [], $items), 'yours', 'id');
        foreach ($held as $index => $registration) {
            $read = $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertStatus(200);
            $yours = $bySession[$sessions[$index]->public_id] ?? null;
            $this->assertIsArray($yours);
            $this->assertSame([$registration->public_id, (string) $read->headers->get('ETag')], [$yours['registration']['id'] ?? null, $yours['registration']['etag'] ?? null], 'It carries the read\'s tag.');
        }

        $this->callOperation('POST', '/api/v1/registrations/'.$held[1]->public_id.'/cancel', [], [...$as, 'If-Match' => (string) $bySession[$sessions[1]->public_id]['registration']['etag']])
            ->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
    }

    /**
     * How many statements one read of a page of the calendar makes, after the same read once before, so that
     * what a first read keeps is not counted.
     *
     * @param  string  $query  The calendar's query.
     * @param  array<string, string>  $headers  The header that names the caller.
     * @param  int  $registrations  How many sessions the page holds, each with a registration of the caller's.
     */
    private function statementsOf(string $query, array $headers, int $registrations): int
    {
        $this->callOperation('GET', '/api/v1/sessions?'.$query, headers: $headers)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read = $this->callOperation('GET', '/api/v1/sessions?'.$query, headers: $headers)->assertStatus(200)->assertJsonCount($registrations, 'items');
            $count = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount($registrations, array_filter((array) $read->json('items'), static fn (mixed $item): bool => is_array($item) && is_array($item['yours']['registration'] ?? null)), 'The page carries each registration.');

        return $count;
    }
}
