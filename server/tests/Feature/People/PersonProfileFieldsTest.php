<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\ProfileFieldValue;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * A person's values of the fields the organization defines, set by their operation and read as fields of
 * the person's own record (docs/design.md MEM-13, PRM-15, SEC-10, D187, R585): each caller reads only the
 * values of the classes they see of the person and sets only those, all of a call or none; another
 * person's id is not found; a retired field gives and takes nothing; a person under 18 on a household's
 * account reads none of another's; and a row of the list of people carries none of them.
 */
final class PersonProfileFieldsTest extends PersonProfileTestCase
{
    public function test_a_person_sets_and_reads_their_own_values_audited_and_cleared_with_null(): void
    {
        [$person, $as] = $this->signedIn();
        $pronouns = $this->field(ProfileFieldVisibility::Name);
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $path = $this->personPath($person, 'profileFields');

        $set = $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $skills->key, 'value' => 'Welding'], ['fieldKey' => $pronouns->key, 'value' => 'they']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);

        $this->assertArrayNotHasKey('adminFields', (array) $set->json(), 'A person does not see the class admins keep for their own work.');
        $set->assertJsonPath('nameFields.0.value', 'they')->assertJsonPath('profileFields.0.value', 'Welding');
        $this->assertSame(['fieldKey', 'name', 'value'], array_keys((array) $set->json('profileFields.0')), 'Whether a value is marked for the directory is the person\'s listing\'s to say, and no one else\'s.');
        $value = $this->stored(ProfileFieldValue::class)->where('person_id', $person->id)->where('profile_field_id', $skills->id)->sole();
        $this->assertSame(['actor_person_id' => $person->public_id, 'operation_id' => 'setPersonProfileFields'], ApiTestCase::withoutTags((array) DB::table('audit_entries')->where('record_type', 'profileFieldValue')->where('record_public_id', $value->public_id)->select('actor_person_id', 'operation_id')->sole()));

        $this->callOperation('PUT', $path, ['values' => [['fieldKey' => $skills->key, 'value' => null]]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('profileFields', [])->assertJsonPath('nameFields.0.value', 'they');
        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->whereKey($value->id)->count());
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $read->assertJsonPath('nameFields.0.fieldKey', $pronouns->key)->assertJsonPath('profileFields', [])->assertJsonMissingPath('adminFields');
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

    public function test_another_persons_values_are_not_found_and_nothing_is_set_on_them(): void
    {
        [, $as] = $this->signedIn();
        $other = $this->people->person();
        $skills = $this->field();
        $this->setValue($other, $skills, 'Their own words');

        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('PUT', $this->personPath($other, 'profileFields'), ['values' => [['fieldKey' => $skills->key, 'value' => 'Changed']]], $this->withTagOf('/api/v1/people/'.$other->public_id, $as))->assertStatus(404);

        $this->assertSame('Their own words', $this->stored(ProfileFieldValue::class)->where('person_id', $other->id)->value('value'));
    }

    public function test_an_admin_reads_and_sets_the_values_only_admins_see(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonUpdate]);
        $person = $this->people->person();
        $notes = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);

        $this->callOperation('PUT', $this->personPath($person, 'profileFields'), ['values' => [['fieldKey' => $notes->key, 'value' => 'Prefers mornings']]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(200)->assertJsonPath('adminFields.0.value', 'Prefers mornings');

        [, $own] = $this->signedIn(person: $person);
        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $own)->assertStatus(200);
        $this->assertArrayNotHasKey('adminFields', (array) $read->json(), 'A person does not read what admins keep about them for their own work.');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonPath('adminFields.0.value', 'Prefers mornings');
    }

    public function test_another_adult_on_a_household_reads_only_the_values_seen_with_the_name_and_a_person_under_18_on_it_reads_none(): void
    {
        ['adult' => $adult, 'minor' => $minor, 'payer' => $payer] = $this->fixture->family();
        $pronouns = $this->field(ProfileFieldVisibility::Name);
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $this->setValue($payer, $pronouns, 'she');
        $this->setValue($payer, $skills, 'Soldering');
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedIn(person: $minor);

        $read = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $asAdult)->assertStatus(200);

        $this->assertSame(['nameFields'], array_values(array_intersect(array_keys((array) $read->json()), ['nameFields', 'profileFields', 'adminFields'])));
        $read->assertJsonPath('nameFields.0.value', 'she');
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $asMinor)->assertStatus(404);
    }

    public function test_a_roles_read_of_another_persons_values_is_one_sensitive_read_and_a_persons_read_of_their_own_is_none(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonView]);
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
        $this->callOperation('GET', '/api/v1/people/'.$this->people->person()->public_id, headers: $as)->assertStatus(404);
    }

    public function test_the_read_of_a_persons_values_alone_is_gone_and_a_row_of_the_list_of_people_carries_none(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonList]);
        $person = $this->people->person(name: 'Rows'.bin2hex(random_bytes(4)));
        $this->setValue($person, $this->field(ProfileFieldVisibility::Name), 'they');

        $this->assertContains($this->call('GET', $this->personPath($person, 'profileFields'), [], [], [], $this->transformHeadersToServerVars($as))->getStatusCode(), [404, 405]);
        $row = $this->callOperation('GET', '/api/v1/people?search='.urlencode($person->display_name), headers: $as)->assertStatus(200)->json('items.0');

        $this->assertIsArray($row);
        $this->assertSame($person->public_id, $row['id']);
        $this->assertSame([], array_values(array_intersect(array_keys($row), ['nameFields', 'profileFields', 'adminFields'])), 'A row leaves out the fields its person\'s read alone gives.');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonPath('nameFields.0.value', 'they');
    }
}
