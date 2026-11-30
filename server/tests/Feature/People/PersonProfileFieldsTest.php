<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\ProfileFieldValue;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * A person's values of the fields the organization defines, set by their operation and read as fields of
 * the person's own record (docs/design.md MEM-13, PRM-15, SEC-10, D187, R585): each caller reads only the
 * values of the classes they see of the person and sets only those, all of a call or none; another
 * person's id is refused; a retired field gives and takes nothing; a person under 18 on a household's
 * account reads none of another's; and a row of the list of people carries none of them.
 */
final class PersonProfileFieldsTest extends PersonProfileTestCase
{
    public function test_a_person_sets_and_reads_their_own_values_audited_and_cleared_with_null(): void
    {
        [$person, $as] = $this->signedIn();
        $pronouns = $this->field(ProfileFieldVisibility::Profile);
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $path = $this->personPath($person, 'profileFields');

        $set = $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $skills->key, 'value' => 'Welding'], ['fieldKey' => $pronouns->key, 'value' => 'they']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $this->assertArrayNotHasKey('adminFields', (array) $set->json(), 'A person does not see the class admins keep for their own work.');
        $this->assertArrayNotHasKey('nameFields', (array) $set->json(), 'No value of the organization\'s fields is seen with the name.');
        $this->assertEqualsCanonicalizing(['they', 'Welding'], array_column((array) $set->json('profileFields'), 'value'));
        $this->assertSame(['fieldKey', 'name', 'type', 'value'], array_keys((array) $set->json('profileFields.0')), 'Whether a value is marked for the directory is the person\'s listing\'s to say, and no one else\'s.');
        $value = $this->stored(ProfileFieldValue::class)->where('person_id', $person->id)->where('profile_field_id', $skills->id)->sole();
        $this->assertSame(['actor_person_id' => $person->public_id, 'operation_id' => 'setPersonProfileFields'], ApiTestCase::withoutTags((array) DB::table('audit_entries')->where('record_type', 'profileFieldValue')->where('record_public_id', $value->public_id)->select('actor_person_id', 'operation_id')->sole()));

        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $skills->key, 'value' => null]]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonCount(1, 'profileFields')->assertJsonPath('profileFields.0.value', 'they');
        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->whereKey($value->id)->count());
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $read->assertJsonPath('profileFields.0.fieldKey', $pronouns->key)->assertJsonCount(1, 'profileFields')->assertJsonMissingPath('adminFields');
    }

    public function test_a_member_never_sets_a_value_only_admins_see_and_a_refused_call_sets_nothing(): void
    {
        [$person, $as] = $this->signedIn();
        $notes = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);
        $skills = $this->field();
        $retired = $this->field();
        $this->fields->retire($retired);
        $path = $this->personPath($person, 'profileFields');

        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $skills->key, 'value' => 'Welding'], ['fieldKey' => $notes->key, 'value' => 'An admin note']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['values.1.fieldKey']]]);
        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $retired->key, 'value' => 'Late']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['values.0.fieldKey']]]);
        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $skills->key, 'value' => 'One'], ['fieldKey' => $skills->key, 'value' => 'Two']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['values.1.fieldKey']]]);
        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $skills->key, 'value' => 'Welding', 'shown' => true]]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['values.0.shown']]]);
        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $skills->key, 'value' => 'Welding']], 'everything' => true], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['everything']]]);

        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->where('person_id', $person->id)->count());
    }

    public function test_another_persons_values_are_refused_and_nothing_is_set_on_them(): void
    {
        [, $as] = $this->signedIn();
        $other = $this->people->person();
        $skills = $this->field();
        $this->setValue($other, $skills, 'Their own words');

        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', $this->personPath($other, 'profileFields'), ['values' => [['fieldKey' => $skills->key, 'value' => 'Changed']]], $this->withTagOf('/api/v1/people/'.$other->public_id, $as))->assertStatus(403);

        $this->assertSame('Their own words', $this->stored(ProfileFieldValue::class)->where('person_id', $other->id)->value('value'));
    }

    public function test_an_admin_reads_and_sets_the_values_only_admins_see(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit]);
        $person = $this->people->person();
        $notes = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);

        $this->callOperation('PUT', $this->personPath($person, 'profileFields'), ['values' => [['fieldKey' => $notes->key, 'value' => 'Prefers mornings']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(200)->assertJsonPath('adminFields.0.value', 'Prefers mornings');

        [, $own] = $this->signedIn(person: $person);
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $own)->assertStatus(200);
        $this->assertArrayNotHasKey('adminFields', (array) $read->json(), 'A person does not read what admins keep about them for their own work.');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonPath('adminFields.0.value', 'Prefers mornings');
    }

    public function test_another_adult_on_a_household_reads_none_of_the_values_and_a_person_under_18_on_it_reads_none(): void
    {
        ['adult' => $adult, 'minor' => $minor, 'payer' => $payer] = $this->fixture->family();
        $pronouns = $this->field(ProfileFieldVisibility::Profile);
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $this->setValue($payer, $pronouns, 'she');
        $this->setValue($payer, $skills, 'Soldering');
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedIn(person: $minor);

        $read = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $asAdult)->assertStatus(200);

        $this->assertSame([], array_values(array_intersect(array_keys((array) $read->json()), ['nameFields', 'profileFields', 'adminFields'])));
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $asMinor)->assertStatus(403);
    }

    public function test_a_roles_read_of_another_persons_values_is_one_sensitive_read_and_a_persons_read_of_their_own_is_none(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->person();
        $this->setValue($person, $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false), 'An admin note');
        [, $own] = $this->signedIn(person: $person);
        $reads = static fn (): int => DB::table('audit_entries')->where('type', 'sensitiveRead')->where('record_public_id', $person->public_id)->where('operation_id', 'readPerson')->count();

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('adminFields.0.value', 'An admin note');
        $this->assertSame(1, $reads());
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $own)->assertStatus(200);
        $this->assertSame(1, $reads(), 'A person reading their own values is no sensitive read.');
    }

    public function test_a_personal_token_reads_and_sets_its_persons_own_values(): void
    {
        ['person' => $person, 'headers' => $as] = $this->callers->withPersonalToken();
        $skills = $this->field();

        $this->callOperation('PUT', $this->personPath($person, 'profileFields'), ['values' => [['fieldKey' => $skills->key, 'value' => 'Lathe']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonPath('profileFields.0.value', 'Lathe');
        $this->callOperation('GET', '/api/v1/people/'.$this->people->person()->public_id, headers: $as)->assertStatus(403);
    }

    public function test_the_read_of_a_persons_values_alone_is_gone_and_a_row_of_the_list_of_people_carries_none(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $person = $this->people->person(name: 'Rows'.bin2hex(random_bytes(4)));
        $this->setValue($person, $this->field(ProfileFieldVisibility::Profile), 'they');

        $this->assertContains($this->call('GET', $this->personPath($person, 'profileFields'), [], [], [], $this->transformHeadersToServerVars($as))->getStatusCode(), [404, 405]);
        $row = $this->callOperation('GET', '/api/v1/people?search='.urlencode($person->display_name), headers: $as)->assertStatus(200)->json('items.0');

        $this->assertIsArray($row);
        $this->assertSame($person->public_id, $row['id']);
        $this->assertSame([], array_values(array_intersect(array_keys($row), ['nameFields', 'profileFields', 'adminFields'])), 'A row leaves out the fields its person\'s read alone gives.');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonPath('profileFields.0.value', 'they');
    }

    public function test_a_value_of_each_type_is_taken_stored_and_answered_in_its_types_form(): void
    {
        [$person, $as] = $this->signedIn();
        $fields = [
            'text' => [$this->field(), '  Welding  ', 'Welding'],
            'whole number' => [$this->field(type: ProfileFieldType::Number), 12.0, 12],
            'decimal' => [$this->field(type: ProfileFieldType::Number), -3.5, -3.5],
            'date' => [$this->field(type: ProfileFieldType::Date), '2000-02-29', '2000-02-29'],
            'yes or no' => [$this->field(type: ProfileFieldType::Boolean), false, false],
            'choice' => [$this->field(type: ProfileFieldType::Choice, choices: ['Wood shop', 'Metal shop']), 'Metal shop', 'Metal shop'],
            'several choices' => [$this->field(type: ProfileFieldType::MultipleChoice, choices: ['Wood shop', 'Metal shop', 'CNC']), ['CNC', 'Wood shop'], ['CNC', 'Wood shop']],
        ];
        $sent = array_values(array_map(static fn (array $field): array => ['fieldKey' => $field[0]->key, 'value' => $field[1]], $fields));

        $this->callOperation('PUT', $this->personPath($person, 'profileFields'), ['values' => $sent], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
        $answered = array_column((array) $read->json('profileFields'), null, 'fieldKey');
        foreach ($fields as $what => [$field, , $expected]) {
            $this->assertSame($expected, $answered[$field->key]['value'] ?? 'missing', "A {$what} is answered in its type's form.");
            $this->assertSame($field->type->value, $answered[$field->key]['type'], "A {$what} is answered with its field's type.");
            $this->assertSame($expected, $this->stored(ProfileFieldValue::class)->where('person_id', $person->id)->where('profile_field_id', $field->id)->sole()->value, "A {$what} is stored in its type's form.");
        }
    }

    public function test_a_value_that_does_not_fit_its_type_is_refused_in_its_types_words_by_its_place_and_nothing_is_set(): void
    {
        [$person, $as] = $this->signedIn();
        $kept = $this->field();
        $misfits = [
            [$this->field(), ['', [], 12, "Two\nlines", str_repeat('x', 1001)], 'Enter one line of text, up to 1,000 characters.'],
            [$this->field(type: ProfileFieldType::Number), ['', [], '12', true, 1234567890, 1.23456], 'Enter a number, such as 12 or 3.5.'],
            [$this->field(type: ProfileFieldType::Date), ['', [], 20000101, '2001-02-29', '1/2/2000'], 'Enter a date.'],
            [$this->field(type: ProfileFieldType::Boolean), ['', [], 'true', 1], 'Choose Yes or No.'],
            [$this->field(type: ProfileFieldType::Choice, choices: ['Wood shop']), ['', [], ['Wood shop'], 'Metal shop'], 'Choose one of the choices offered.'],
            [$this->field(type: ProfileFieldType::MultipleChoice, choices: ['Wood shop', 'CNC']), ['', [], 'Wood shop', ['Wood shop', 'Wood shop'], ['Metal shop'], [1], ['a' => 'Wood shop']], 'Choose only from the choices offered.'],
        ];

        // Each call sends the next misfit of every type at once, after a value that fits.
        for ($round = 0; $round < 7; $round++) {
            $values = [['fieldKey' => $kept->key, 'value' => 'Kept out']];
            $expected = [];
            foreach ($misfits as [$field, $sent, $words]) {
                if (array_key_exists($round, $sent)) {
                    $expected['values.'.count($values).'.value'] = $words;
                    $values[] = ['fieldKey' => $field->key, 'value' => $sent[$round]];
                }
            }
            $this->callOperation('PUT', $this->personPath($person, 'profileFields'), ['values' => $values], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
                ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields', $expected);
        }

        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->where('person_id', $person->id)->count(), 'Nothing of a refused call is set.');
    }

    public function test_a_choice_taken_off_stays_answered_and_is_taken_back_unchanged_while_another_not_offered_is_refused(): void
    {
        [$person, $as] = $this->signedIn();
        [, $manager] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $shop = $this->field(type: ProfileFieldType::Choice, choices: ['Wood shop', 'Metal shop']);
        $shops = $this->field(type: ProfileFieldType::MultipleChoice, choices: ['Wood shop', 'Metal shop', 'CNC']);
        $this->setValue($person, $shop, 'Wood shop');
        $this->setValue($person, $shops, ['Wood shop', 'CNC']);
        foreach ([$shop, $shops] as $field) {
            $this->callOperation('PATCH', "/api/v1/profileFields/{$field->key}", ['choices' => ['Metal shop', 'Laser cutting']], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $manager))->assertStatus(200);
        }
        $path = $this->personPath($person, 'profileFields');

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
        $answered = array_column((array) $read->json('profileFields'), 'value', 'fieldKey');
        $this->assertSame(['Wood shop', ['Wood shop', 'CNC']], [$answered[$shop->key], $answered[$shops->key]]);
        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $shop->key, 'value' => 'Wood shop'], ['fieldKey' => $shops->key, 'value' => ['CNC', 'Laser cutting', 'Wood shop']]]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $shops->key, 'value' => ['Metal shop', 'Sewing']]]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(400)->assertJsonPath('error.fields', ['values.0.value' => 'Choose only from the choices offered.']);
        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $shop->key, 'value' => 'Metal shop']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $shop->key, 'value' => 'Wood shop']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(400)->assertJsonPath('error.fields', ['values.0.value' => 'Choose one of the choices offered.']);

        $stored = $this->stored(ProfileFieldValue::class)->where('person_id', $person->id)->get()->keyBy('profile_field_id');
        $this->assertSame(['Metal shop', ['CNC', 'Laser cutting', 'Wood shop']], [$stored->get($shop->id)?->value, $stored->get($shops->id)?->value]);
    }
}
