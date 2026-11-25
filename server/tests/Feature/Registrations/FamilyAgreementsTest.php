<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Registrations\Registration;
use PHPUnit\Framework\Attributes\Group;

/**
 * An adult whom another adult of their household registers signs their own agreements (docs/design.md
 * EVT-3, AGR-5, AGR-6, EVT-12): the registration is confirmed with something still to sign, the roster
 * answers what is left, a scan leaves them arrived and waiting to sign, and whoever registered them is
 * given nothing of what they have signed.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class FamilyAgreementsTest extends AttendanceTestCase
{
    public function test_an_adult_registered_by_another_is_confirmed_with_something_to_sign_waits_at_the_scan_and_the_registrar_is_told_none_of_it(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        $this->signAgreement($payer);
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $byPayer = $this->signedIn(person: $payer)[1];

        $made = $this->callOperationFromRead('POST', '/api/v1/people/'.$adult->public_id.'/eventRegistrations', ['eventId' => $event->public_id], [...$byPayer, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);

        $this->answered($made, 201, 'the payer registers the adult');
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $adult->id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);
        $this->assertNotNull($registration->confirmed_at, 'Confirmed, with something still to sign.');
        $this->assertSame($payer->id, $registration->registered_by_person_id);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $admin] = $this->signedIn([Permission::EventsEventCheckInCreate, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsEventRegistrationSearchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $roster = (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $admin)->assertStatus(200)->json('items');
        $row = array_values(array_filter($roster, static fn (mixed $item): bool => is_array($item) && ($item['person']['id'] ?? null) === $adult->public_id))[0] ?? [];
        $this->assertNotSame([], $row['toSign'] ?? [], 'The roster answers what the adult has still to sign.');

        $this->checkIn($event, $registration, $meeting, $admin)->assertStatus(201)->assertJsonPath('checkedInAt', null)->assertJsonCount(1, 'toSign');

        $read = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $byPayer)->assertStatus(200);
        $this->assertNull($read->json('toSign'), 'Whoever registered them is given nothing of what they have signed.');
        $listed = $this->callOperation('GET', '/api/v1/people/'.$adult->public_id.'/eventRegistrations', headers: $byPayer);
        foreach ($listed->getStatusCode() === 200 ? (array) $listed->json('items') : [] as $item) {
            $this->assertIsArray($item);
            $this->assertNull($item['toSign'] ?? null, 'Nor in the list of the adult\'s registrations.');
        }
    }
}
