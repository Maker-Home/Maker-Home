<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Access\AccessWords;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Finding a person registered for a class by a typed name (docs/design.md EVT-9, HW-11), as its instructor
 * and as a tablet pointed at it: fewer than three letters is refused with what to do; a word of the display
 * name that starts with what was typed is found, ignoring case and accents and across words, and a letter
 * inside a word is not; at most five come, by name; a person not registered and a person on the waiting
 * list are not found; each match holds the registration's id and the name shortened, and nothing else; and
 * the answer is not to be stored. Spaces and hyphens are not letters, so they alone list nobody; and a
 * key or a role holder who would not be given a person's name by the roster does not find them.
 */
final class RegistrationSearchTest extends CheckInTabletTestCase
{
    public function test_fewer_than_three_letters_are_refused_and_a_word_start_is_found_ignoring_case_and_accents(): void
    {
        $at = $this->classAtItsStart([$this->people->person(name: 'Zoë Ångström-Lee')]);
        $registration = $at['registrations'][2];
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);

        $this->search($at['event'], 'zo', $at['teacher'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.name', 'Type at least three letters of the name.');
        foreach (['ANGS', 'zoe ang', 'lee', 'Ångström'] as $typed) {
            $this->assertSame([$registration->public_id], array_column((array) $this->search($at['event'], $typed, $this->asHardware($tablet))->assertStatus(200)->json('items'), 'registrationId'), "Found by {$typed}.");
        }
        $this->assertSame([], $this->search($at['event'], 'gstr', $at['teacher'])->assertStatus(200)->json('items'), 'A letter inside a word finds nothing.');
        $this->assertSame([], $this->search($at['event'], 'zo%', $at['teacher'])->assertStatus(200)->json('items'), 'What was typed is matched as letters.');
    }

    public function test_at_most_five_come_by_name_each_with_its_id_and_name_alone_and_the_answer_is_not_stored(): void
    {
        $long = $this->people->person(name: 'Pat '.str_repeat('Longname', 6));
        $at = $this->classAtItsStart([...array_map(fn (string $name): Person => $this->people->person(name: $name), ['Pat Quill', 'Pat Adams', 'Pat Moss', 'Pat Zane', 'Pat Brook', 'Pat Ellis']), $long]);
        $this->people->person(name: 'Pat Unregistered');

        $found = $this->search($at['event'], 'pat', $at['teacher'])->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame(['Pat Adams', 'Pat Brook', 'Pat Ellis', AccessWords::shortName($long->display_name), 'Pat Moss'], array_column((array) $found->json('items'), 'name'), 'By name, the long one shortened.');
        $this->assertSame(['etag', 'registrationId', 'name'], array_keys((array) $found->json('items.0')));
        $this->assertSame([], $this->search($at['event'], 'unregistered', $at['teacher'])->assertStatus(200)->json('items'), 'A person not registered is not found.');
    }

    public function test_a_person_on_the_waiting_list_is_not_found(): void
    {
        $event = $this->aClass(courseId: $this->ground->membersCourse($this->money(0), 1)->id);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $seated = $this->member(null);
        $this->registered($event, $seated);
        $waiting = $this->member(null);
        [, $theirs] = $this->signedIn(person: $waiting);
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/waitlistEntries', ['quantity' => 1], [...$theirs, 'Idempotency-Key' => 'join-'.$this->unknownId()->value])->assertStatus(201);
        [, $as] = $this->signedIn(person: $teacher);

        $this->assertSame([], $this->search($event, $this->tailOf($waiting), $as)->assertStatus(200)->json('items'));
        $this->assertCount(1, (array) $this->search($event, $this->tailOf($seated), $as)->assertStatus(200)->json('items'));
    }

    public function test_spaces_and_hyphens_are_not_letters_of_a_name(): void
    {
        $at = $this->classAtItsStart([$this->people->person(name: 'Ann Smith')]);
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);

        foreach (['---', '--8', 'a--', ' - a '] as $typed) {
            $this->search($at['event'], $typed, $this->asHardware($tablet))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
                ->assertJsonPath('error.fields.name', 'Type at least three letters of the name.');
        }
        $this->assertSame([$at['registrations'][2]->public_id], array_column((array) $this->search($at['event'], 'ann--sm', $this->asHardware($tablet))->assertStatus(200)->json('items'), 'registrationId'), 'Three once folded is enough.');
    }

    public function test_a_caller_who_searches_registrations_finds_the_registrations_they_read_by_name(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $name = $this->tailOf($at['people'][0]);
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView]);
        [, $holder] = $this->signedIn([Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView]);

        $this->assertCount(1, (array) $this->search($at['event'], $name, $at['teacher'])->assertStatus(200)->json('items'), 'The instructor finds them.');
        $this->assertCount(1, (array) $this->search($at['event'], $name, $this->asHardware($tablet))->assertStatus(200)->json('items'), 'The tablet pointed at the class finds them.');
        $this->assertCount(1, (array) $this->search($at['event'], $name, KeysAlone::headers($key))->assertStatus(200)->json('items'), 'A key that searches registrations finds the registrations it reads.');
        $this->assertCount(1, (array) $this->search($at['event'], $name, $holder)->assertStatus(200)->json('items'), 'So does a role holder.');
    }
}
