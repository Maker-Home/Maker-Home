<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;

/**
 * A check-in tablet reads no message about a registration (docs/design.md EVT-46, HW-11): neither permission of
 * the messages is in any type of hardware's preset, so a tablet pointed at a class reads no thread of its
 * registrations, reads no roster, and the rows it finds carry no count of messages, while an instructor of the class reads both.
 */
final class CheckInTabletMessagesTest extends CheckInTabletTestCase
{
    public function test_no_preset_holds_a_permission_of_the_messages(): void
    {
        $messages = [Permission::EventsEventRegistrationMessageView, Permission::EventsEventRegistrationMessageCreate, Permission::EventsEventRegistrationMessageMineView, Permission::EventsEventRegistrationMessageMineCreate];

        foreach (HardwareType::cases() as $type) {
            $this->assertSame([], array_values(array_filter($type->permissions(), static fn (Permission $permission): bool => in_array($permission, $messages, true))), $type->value);
        }
    }

    public function test_a_pointed_tablet_reads_no_thread_and_its_rows_carry_no_count_of_messages(): void
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $tablet = $this->hardwareOf();
        $this->point($event, $tablet['hardware']->public_id, $asTeacher)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/messages', ['text' => 'A question for the class.'], [...$asTeacher, 'Idempotency-Key' => 'message-'.$this->unknownId()->value])->assertStatus(201);
        $asTablet = $this->asHardware($tablet);

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id.'/messages', headers: $asTablet)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id.'?include=messages', headers: $asTablet)->assertJsonMissingPath('included.messages');
        // A tablet's preset reads no roster, so no list of rows it reads carries a count of messages.
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $asTablet)->assertStatus(403);
        $found = (array) $this->search($event, $this->tailOf($person), $asTablet)->assertStatus(200)->json('items');
        $this->assertNotSame([], $found, 'The tablet finds the person at the class it is pointed at.');
        $this->assertSame([[], []], [array_column($found, 'messageCount'), array_column($found, 'lastMessageAt')], 'Its rows carry no count of messages.');
        $rows = (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $asTeacher)->assertStatus(200)->json('items');
        $this->assertSame(1, $rows[0]['messageCount'] ?? null, 'An instructor of the class reads the count.');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id.'/messages', headers: $asTeacher)->assertStatus(200)->assertJsonCount(1, 'items');
    }
}
