<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * A session's `yours` carries the registration its caller holds with the read's tag, so a client cancels from the
 * session's page with no read of the registration (EVT-3, API-26).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class SessionYoursRegistrationTest extends RegistrationsTestCase
{
    public function test_yours_carries_the_registration_with_its_reads_tag(): void
    {
        $sessions = array_map(fn (int $hours): Session => $this->sessions->membersClass($this->ground->area(), $this->category, $this->ground->membersProgram($this->money(0), 4), CarbonImmutable::now()->addHours($hours)->startOfHour()->toDateTimeImmutable()), [30, 54, 78]);
        $person = $this->member();
        $held = array_map(fn (Session $session): Registration => $this->registrations->registered($session, $person)->registrations[0], $sessions);
        $this->work();
        [, $as] = $this->signedIn(person: $person);
        $query = 'from='.CarbonImmutable::now()->utc()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(5)->format('Y-m-d').'&categoryId='.$this->category->id;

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
}
