<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\People\ContactPointType;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Support\Audit\AuditPathViolation;
use App\Support\People\EmergencyContact;
use App\Support\People\NewPerson;
use App\Support\People\PostalAddress;
use App\Support\People\UpdateDetailsRequest;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;

/**
 * People's records are made, found and changed through one service, each change audited and announced
 * (docs/design.md MEM-1, MEM-13, AUD-1).
 */
final class PersonRecordServiceTest extends PeopleTestCase
{
    private PersonRepository $people;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->people = $this->app->make(PersonRepository::class);
    }

    public function test_a_person_is_made_with_their_details_and_no_sign_in(): void
    {
        $born = $this->fifteenth()->subYears(36)->setTime(13, 0);
        $person = $this->people->create(new NewPerson(
            legalName: 'Made Person',
            dateOfBirth: $born,
            email: 'made-'.bin2hex(random_bytes(4)).'@example.org',
            phone: '+1 555 010 2000',
            postalAddress: new PostalAddress(['1 First Line', 'Unit 2'], 'Town', 'Region', '12345', 'US'),
            emergencyContact: new EmergencyContact('Contact Name', '+1 555 010 3000', 'Sibling'),
        ));

        $stored = $this->fresh($person);
        $this->assertSame('Made Person', $stored->display_name);
        $this->assertSame($born->format('Y-m-d'), $stored->date_of_birth);
        $this->assertEquals(new PostalAddress(['1 First Line', 'Unit 2'], 'Town', 'Region', '12345', 'US'), $stored->postalAddress());
        $this->assertEquals(new EmergencyContact('Contact Name', '+1 555 010 3000', 'Sibling'), $stored->emergencyContact());
        $this->assertSame('+1 555 010 2000', $this->people->getPhone($stored)?->value);
        $this->assertTrue($this->people->getEmail($stored)?->for_messages);
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($stored));
        $this->assertSame(PublicId::LENGTH, strlen($stored->public_id));
        $this->assertSame([['personId' => $stored->public_id]], $this->announced(HookName::PersonCreated));
        $this->assertSame(1, $this->entries('person', $stored->public_id, 'created'));
    }

    public function test_a_person_is_not_made_with_nobody_acting(): void
    {
        $this->actors->forget();
        $name = 'Nobody Acting '.bin2hex(random_bytes(4));

        try {
            $this->people->create(new NewPerson($name));
            $this->fail('The person was made with nobody acting.');
        } catch (AuditPathViolation) {
        }
        $this->assertSame(0, DB::table('people')->where('display_name', $name)->count());
    }

    public function test_find_answers_a_standing_person_and_nothing_for_an_id_of_the_wrong_shape(): void
    {
        $person = $this->fixture->person();

        $this->assertSame($person->id, $this->people->find($person->public_id)?->id);
        $this->assertNull($this->people->find('short'));
        $this->assertNull($this->people->find(str_repeat('A', PublicId::LENGTH)));
    }

    public function test_changing_details_changes_only_what_is_sent(): void
    {
        $person = $this->fixture->personWithEveryDetail();
        $email = $this->people->getEmail($person)?->value;
        $this->hooks->announced = [];

        $this->people->updateDetails($person, new UpdateDetailsRequest(changesPhone: true, phone: '+1 555 999 0000'));

        $stored = $this->fresh($person);
        $this->assertSame('+1 555 999 0000', $this->people->getPhone($stored)?->value);
        $this->assertSame($email, $this->people->getEmail($stored)?->value);
        $this->assertNotNull($stored->postalAddress());
        $this->assertNotNull($stored->emergencyContact());
        $this->assertSame([['personId' => $person->public_id]], $this->announced(HookName::PersonUpdated));
        $this->assertSame([['phone']], array_column($this->hooks->announced, 2), 'The hook names the one field that changed.');
    }

    public function test_a_change_names_each_field_that_changed_by_its_name_in_the_api_and_no_other(): void
    {
        $person = $this->fixture->personWithEveryDetail();
        $this->hooks->announced = [];

        $this->people->updateDetails($person, new UpdateDetailsRequest(
            changesEmail: true, email: 'named-'.bin2hex(random_bytes(4)).'@example.org',
            changesPhone: true, phone: $this->people->getPhone($person)?->value,
            changesPostalAddress: true, postalAddress: $this->fresh($person)->postalAddress(),
            changesEmergencyContact: true, emergencyContact: new EmergencyContact('Other Contact', '+1 555 010 3001', 'Friend'),
        ));
        $this->people->updateDetails($person, new UpdateDetailsRequest(changesPostalAddress: true));

        $this->assertSame([['email', 'emergencyContact'], ['postalAddress']], array_column($this->hooks->announced, 2));
    }

    public function test_a_detail_sent_as_null_is_removed(): void
    {
        $person = $this->fixture->personWithEveryDetail();

        $this->people->updateDetails($person, new UpdateDetailsRequest(
            changesEmail: true, changesPhone: true, changesPostalAddress: true, changesEmergencyContact: true,
        ));

        $stored = $this->fresh($person);
        $this->assertNull($stored->postalAddress());
        $this->assertNull($stored->emergencyContact());
        $this->assertSame([], $this->people->getContactPoints($stored));
    }

    public function test_a_change_that_changes_nothing_writes_and_announces_nothing(): void
    {
        $person = $this->fixture->person();
        $email = (string) $this->people->getEmail($person)?->value;
        $this->hooks->announced = [];

        $this->people->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $email, changesPostalAddress: true));
        $this->people->setLegalName($person, $person->display_name);

        $this->assertSame([], $this->hooks->announced);
        $this->assertSame(0, $this->entries('person', $person->public_id, 'updated'));
    }

    public function test_a_new_email_address_replaces_the_old_one_in_place_and_clears_what_belonged_to_it(): void
    {
        $person = $this->fixture->person();
        $point = $this->people->getEmail($person);
        $this->assertInstanceOf(ContactPoint::class, $point);

        $this->people->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: 'changed-'.bin2hex(random_bytes(4)).'@example.org'));

        $after = $this->people->getEmail($person);
        $this->assertInstanceOf(ContactPoint::class, $after);
        $this->assertSame($point->id, $after->id);
        $this->assertStringStartsWith('changed-', $after->value);
        $this->assertNull($after->confirmed_at);
        $this->assertSame(1, $this->entries('contactPoint', $point->public_id, 'updated'));
    }

    public function test_removing_the_email_messages_go_to_sends_them_to_the_sign_in_address(): void
    {
        $person = $this->fixture->person();
        $signIn = 'only-'.bin2hex(random_bytes(4)).'@example.org';
        $this->people->updateDetails($person, new UpdateDetailsRequest(changesEmail: true));
        $this->app->make(SignInAddressRepository::class)->changeOwnAddress($person, $signIn);
        $this->assertSame($signIn, $this->people->getEmail($person)?->value);

        $this->people->updateDetails($person, new UpdateDetailsRequest(changesEmail: true));

        $this->assertSame($signIn, $this->people->getEmail($person)->value, 'A person who signs in is written at that address where they set no other (MEM-21).');
        $this->assertSame($signIn, $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value);
    }

    public function test_messages_can_go_to_the_sign_in_address_when_the_person_says_so(): void
    {
        $person = $this->fixture->withSignIn();
        $signIn = $this->app->make(SignInAddressRepository::class)->findForPerson($person);
        $this->assertNotNull($signIn);

        $this->people->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: strtoupper($signIn->value)));

        $email = $this->people->getEmail($person);
        $this->assertSame($signIn->id, $email?->id);
        $this->assertCount(1, array_filter($this->people->getContactPoints($person), static fn (ContactPoint $point): bool => $point->type === ContactPointType::Email));
    }

    public function test_the_name_is_kept_apart_from_the_trail_like_every_other_detail(): void
    {
        $name = 'Apart '.bin2hex(random_bytes(6));
        $person = $this->people->create(new NewPerson($name));
        $this->people->setLegalName($person, "{$name} Corrected");

        $entries = DB::table('audit_entries')->where('record_type', 'person')->where('record_public_id', $person->public_id)->get();

        $this->assertCount(2, $entries);
        $this->assertStringNotContainsString($name, (string) json_encode($entries));
    }

    public function test_a_change_compares_with_what_is_stored_and_not_with_a_copy_loaded_before_another_change(): void
    {
        $person = $this->fixture->personWithEveryDetail();
        $name = $person->display_name;
        $line = $person->postal_line_1;
        $stale = $this->fresh($person);
        $this->people->setLegalName($person, 'Changed Meanwhile');
        $this->people->updateDetails($person, new UpdateDetailsRequest(changesPostalAddress: true));
        $this->hooks->announced = [];

        $named = $this->people->setLegalName($stale, $name);
        $this->assertInstanceOf(Person::class, $named);
        $this->people->updateDetails($stale, new UpdateDetailsRequest(changesPostalAddress: true, postalAddress: new PostalAddress([(string) $line], 'Sample City', 'Sample Region', '00000', 'US')));

        $this->assertSame($name, $this->fresh($person)->display_name, 'Changing back to the value the stale copy held is a change.');
        $this->assertSame($line, $this->fresh($person)->postal_line_1);
        $this->assertSame($name, $named->display_name);
        $this->assertCount(2, $this->announced(HookName::PersonUpdated));
    }

    public function test_the_name_and_the_date_of_birth_are_corrected_and_announced(): void
    {
        $person = $this->fixture->person();
        $this->hooks->announced = [];

        $this->people->setLegalName($person, 'Corrected Name');
        $this->people->correctDateOfBirth($person, $this->fifteenth()->subYears(25));
        $this->people->correctDateOfBirth($person, null);

        $stored = $this->fresh($person);
        $this->assertSame('Corrected Name', $stored->display_name);
        $this->assertNull($stored->date_of_birth);
        $this->assertCount(3, $this->announced(HookName::PersonUpdated));
        $this->assertSame([['legalName', 'displayName'], ['dateOfBirth'], ['dateOfBirth']], array_column($this->hooks->announced, 2));
        $this->assertSame(3, $this->entries('person', $person->public_id, 'updated'));
    }

    public function test_the_display_name_follows_the_legal_name_until_it_differs(): void
    {
        $person = $this->people->create(new NewPerson('Ada Follows'));
        $chosen = $this->people->create(new NewPerson('Bea Chosen', displayName: 'Bee'));
        $this->assertSame(['Ada Follows', 'Ada Follows'], [$person->legal_name, $person->display_name], 'A display name left out is a copy of the legal name.');
        $this->assertSame(['Bea Chosen', 'Bee'], [$chosen->legal_name, $chosen->display_name]);

        $this->people->setLegalName($person, 'Ada Followed');
        $this->assertSame('Ada Followed', $this->fresh($person)->display_name, 'While the two are the same, the display name is written with the legal name.');

        $this->people->updateDetails($person, new UpdateDetailsRequest(displayName: 'Ada'));
        $this->people->setLegalName($person, 'Ada Kept Apart');
        $this->people->updateDetails($chosen, new UpdateDetailsRequest(legalName: 'Bea Renamed'));
        $this->assertSame(['Ada Kept Apart', 'Ada'], [$this->fresh($person)->legal_name, $this->fresh($person)->display_name], 'Once the person changed it, the display name stays theirs.');
        $this->assertSame(['Bea Renamed', 'Bee'], [$this->fresh($chosen)->legal_name, $this->fresh($chosen)->display_name]);

        $this->people->updateDetails($person, new UpdateDetailsRequest(displayName: 'Ada Same', legalName: 'Ada Same'));
        $this->people->updateDetails($person, new UpdateDetailsRequest(legalName: 'Ada Same Again'));
        $this->assertSame('Ada Same Again', $this->fresh($person)->display_name, 'Made the same again, the display name follows again.');
    }
}
