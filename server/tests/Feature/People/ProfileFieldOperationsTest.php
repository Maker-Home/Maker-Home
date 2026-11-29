<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
use App\Support\People\NewProfileField;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The operations on the fields the organization defines (docs/design.md MEM-13, DIR-1): anyone lists those
 * in use; an admin who manages them makes one, once for one idempotency key, changes it and retires it.
 * A key is never used twice, a field only admins see is never offered in the directory, and each operation
 * refuses a field it does not declare.
 */
final class ProfileFieldOperationsTest extends PersonProfileTestCase
{
    public function test_a_field_is_made_once_for_its_key_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $key = 'skills'.bin2hex(random_bytes(4));
        $headers = [...$as, 'Idempotency-Key' => 'field-'.$this->unknownId()->value];
        $body = ['key' => $key, 'name' => 'Skills', 'type' => 'text', 'visibility' => 'profile', 'inWebsiteDirectory' => true];

        $response = $this->callOperation('POST', '/api/v1/profileFields', $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', '/api/v1/profileFields', $body, $headers)->assertStatus(201);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['key', 'etag', 'name', 'type', 'choices', 'visibility', 'inWebsiteDirectory', 'valueCount', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $this->assertSame(['text', null, 0], [$response->json('type'), $response->json('choices'), $response->json('valueCount')]);
        $this->assertSame($response->json(), $again->json(), 'A repeat is answered with the first answer.');
        $field = $this->stored(ProfileField::class)->where('key', $key)->sole();
        $entry = DB::table('audit_entries')->where('record_type', 'profileField')->where('record_public_id', $field->public_id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createProfileField'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_field_is_refused_without_a_key_with_its_key_taken_with_a_field_undeclared_and_offered_in_the_directory_for_admins_alone(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $taken = $this->field();
        $retired = $this->field();
        $this->fields->retire($retired);
        $send = fn (array $body): TestResponse => $this->callOperation('POST', '/api/v1/profileFields', $body, [...$as, 'Idempotency-Key' => 'field-'.$this->unknownId()->value]);
        $fresh = 'fresh'.bin2hex(random_bytes(4));

        $this->callOperation('POST', '/api/v1/profileFields', ['key' => $fresh, 'name' => 'No key', 'type' => 'text', 'visibility' => 'name'], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $send(['key' => $taken->key, 'name' => 'Again', 'type' => 'text', 'visibility' => 'name'])->assertStatus(400)->assertJsonPath('error.fields.key', 'You can\'t use this key. A field has it already, or had it before it was deleted.');
        $send(['key' => $retired->key, 'name' => 'Again', 'type' => 'text', 'visibility' => 'name'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $send(['key' => $fresh, 'name' => 'Notes', 'type' => 'text', 'visibility' => 'admin', 'inWebsiteDirectory' => true])->assertStatus(400)->assertJsonPath('error.fields.inWebsiteDirectory', 'You can\'t show a field only admins see in the website directory.');
        $send(['key' => $fresh, 'name' => 'Odd', 'type' => 'text', 'visibility' => 'roles'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['visibility']]]);
        $send(['key' => $fresh, 'name' => 'No type', 'visibility' => 'name'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $send(['key' => $fresh, 'name' => 'Extra', 'type' => 'text', 'visibility' => 'name', 'required' => true])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['required']]]);

        $this->assertSame(0, $this->stored(ProfileField::class)->where('key', $fresh)->count());
    }

    public function test_anyone_lists_the_fields_in_use_and_a_retired_field_is_listed_nowhere_and_found_by_no_path(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $kept = $this->field();
        $retired = $this->field();

        $this->assertEquals(['key' => $retired->key, 'valuesRemoved' => 0], self::withoutTags($this->callOperation('DELETE', "/api/v1/profileFields/{$retired->key}", headers: $this->withRowTagOf('/api/v1/profileFields', 'key', $retired->key, $as))->assertStatus(200)->json()));

        $keys = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/profileFields?limit=200'.($cursor === null ? '' : '&cursor='.$cursor))->assertStatus(200);
            $keys = [...$keys, ...array_column((array) $page->json('items'), 'key')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $this->assertContains($kept->key, $keys);
        $this->assertNotContains($retired->key, $keys);
        $this->callOperation('DELETE', "/api/v1/profileFields/{$retired->key}", headers: $this->withRowTagOf('/api/v1/profileFields', 'key', $retired->key, $as))->assertStatus(404);
        $this->callOperation('PATCH', "/api/v1/profileFields/{$retired->key}", ['name' => 'Back'], $this->withRowTagOf('/api/v1/profileFields', 'key', $retired->key, $as))->assertStatus(404);
        $this->assertNotNull($this->stored(ProfileField::class)->whereKey($retired->id)->value('retired_at'), 'A retired field is kept, with when it was retired.');
        $this->callOperation('GET', '/api/v1/profileFields?sort=name')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    public function test_the_fields_only_admins_see_are_listed_only_to_who_sees_that_class_of_everyone_or_manages_the_fields(): void
    {
        $shared = $this->field(ProfileFieldVisibility::Name);
        $private = $this->field(ProfileFieldVisibility::Profile);
        $notes = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);
        [, $member] = $this->member();
        [, $manager] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        [, $viewer] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        foreach (['nobody' => [], 'a member' => $member] as $who => $as) {
            $keys = $this->listed($as);
            $this->assertContains($shared->key, $keys, "{$who} reads the fields of the name's class.");
            $this->assertContains($private->key, $keys, "{$who} reads the fields of the profile's class.");
            $this->assertNotContains($notes->key, $keys, "{$who} is not told what admins record about members.");
        }
        foreach (['an admin who manages the fields' => $manager, 'an admin who sees the admins\' class' => $viewer] as $who => $as) {
            $this->assertContains($notes->key, $this->listed($as), "{$who} reads the fields only admins see.");
        }
    }

    public function test_a_field_with_values_is_never_opened_to_a_wider_class_and_is_narrowed_or_opened_while_it_has_none(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $notes = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $empty = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);
        $person = $this->people->person();
        $this->setValue($person, $notes, 'An admin note');
        $this->setValue($person, $skills, 'Welding');

        foreach (['name', 'profile'] as $wider) {
            $this->callOperation('PATCH', "/api/v1/profileFields/{$notes->key}", ['visibility' => $wider], $this->withRowTagOf('/api/v1/profileFields', 'key', $notes->key, $as))->assertStatus(400)
                ->assertJsonPath('error.fields.visibility', 'You can\'t show this field to more people while people have values for it. Delete it and make a new field.');
        }
        $this->callOperation('PATCH', "/api/v1/profileFields/{$skills->key}", ['visibility' => 'name'], $this->withRowTagOf('/api/v1/profileFields', 'key', $skills->key, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['visibility']]]);
        $this->callOperation('PATCH', "/api/v1/profileFields/{$skills->key}", ['visibility' => 'admin', 'inWebsiteDirectory' => false], $this->withRowTagOf('/api/v1/profileFields', 'key', $skills->key, $as))->assertStatus(200)->assertJsonPath('visibility', 'admin');
        $this->callOperation('PATCH', "/api/v1/profileFields/{$empty->key}", ['visibility' => 'name'], $this->withRowTagOf('/api/v1/profileFields', 'key', $empty->key, $as))->assertStatus(200)->assertJsonPath('visibility', 'name');

        $this->assertSame(ProfileFieldVisibility::Admin, $this->stored(ProfileField::class)->whereKey($notes->id)->firstOrFail()->visibility);
    }

    public function test_the_key_new_is_refused_when_a_field_is_made_and_a_field_keyed_new_is_still_read_changed_and_retired(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $send = fn (string $key): TestResponse => $this->callOperation('POST', '/api/v1/profileFields', ['key' => $key, 'name' => 'Sample', 'type' => 'text', 'visibility' => 'name'], [...$as, 'Idempotency-Key' => 'field-'.$this->unknownId()->value]);

        $send('new')->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.key', 'You can\'t use new as a key. Choose another key.');
        $this->assertSame(0, $this->stored(ProfileField::class)->where('key', 'new')->count());
        $send('newer')->assertStatus(201)->assertJsonPath('key', 'newer');
        $send('renew')->assertStatus(201)->assertJsonPath('key', 'renew');

        $this->fields->create(new NewProfileField('new', 'Made before the rule', ProfileFieldVisibility::Profile, false, ProfileFieldType::Text, null));
        $this->callOperation('GET', '/api/v1/profileFields/new/neighbors', headers: $as)->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/profileFields/new', ['name' => 'Renamed'], $this->withRowTagOf('/api/v1/profileFields', 'key', 'new', $as))->assertStatus(200)->assertJsonPath('name', 'Renamed');
        $this->callOperation('DELETE', '/api/v1/profileFields/new', headers: $this->withRowTagOf('/api/v1/profileFields', 'key', 'new', $as))->assertStatus(200)->assertJsonPath('key', 'new');
    }

    public function test_retiring_a_field_removes_every_value_of_it_through_the_audit_trail_and_says_how_many(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $field = $this->field();
        $kept = $this->field();
        $people = [$this->people->person(), $this->people->person()];
        foreach ($people as $person) {
            $this->setValue($person, $field, 'Soon gone');
            $this->setValue($person, $kept, 'Stays');
        }
        $values = $this->stored(ProfileFieldValue::class)->where('profile_field_id', $field->id)->pluck('public_id')->all();

        $this->assertEquals(['key' => $field->key, 'valuesRemoved' => 2], self::withoutTags($this->callOperation('DELETE', "/api/v1/profileFields/{$field->key}", headers: $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(200)->json()));

        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->where('profile_field_id', $field->id)->count());
        $this->assertSame(2, $this->stored(ProfileFieldValue::class)->where('profile_field_id', $kept->id)->count());
        $removed = DB::table('audit_entries')->where('record_type', 'profileFieldValue')->whereIn('record_public_id', $values)->where('action', 'deleted')->get();
        $this->assertCount(2, $removed);
        $this->assertSame([[$admin->public_id, 'retireProfileField']], array_values(array_unique(array_map(static fn (object $entry): array => [$entry->actor_person_id, $entry->operation_id], $removed->all()), SORT_REGULAR)));
    }

    public function test_a_change_sets_what_is_sent_and_never_offers_a_field_only_admins_see_in_the_directory(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $field = $this->field(ProfileFieldVisibility::Profile, inWebsiteDirectory: true);
        $path = "/api/v1/profileFields/{$field->key}";

        $this->callOperation('PATCH', $path, ['name' => 'Interests', 'visibility' => 'name'], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(200)
            ->assertJsonPath('name', 'Interests')->assertJsonPath('visibility', 'name')->assertJsonPath('inWebsiteDirectory', true)->assertJsonPath('key', $field->key);
        $this->callOperation('PATCH', $path, ['visibility' => 'admin'], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['inWebsiteDirectory']]]);
        $this->callOperation('PATCH', $path, ['visibility' => 'admin', 'inWebsiteDirectory' => false], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(200)->assertJsonPath('visibility', 'admin');
        $this->callOperation('PATCH', $path, ['key' => 'another'], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $this->callOperation('PATCH', $path, [], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $stored = $this->stored(ProfileField::class)->whereKey($field->id)->firstOrFail();
        $this->assertSame(['Interests', ProfileFieldVisibility::Admin, false], [$stored->name, $stored->visibility, $stored->in_website_directory]);
    }

    public function test_fields_are_made_changed_and_retired_only_by_an_admin_who_manages_them_with_a_full_token(): void
    {
        $field = $this->field();
        [, $member] = $this->member();
        $body = ['key' => 'memberMade', 'name' => 'No', 'type' => 'text', 'visibility' => 'name'];
        $key = ['Idempotency-Key' => 'field-'.$this->unknownId()->value];

        $this->callOperation('POST', '/api/v1/profileFields', $body, [...$member, ...$key])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/profileFields', $body, $key)->assertStatus(401);
        $this->callOperation('PATCH', "/api/v1/profileFields/{$field->key}", ['name' => 'Changed'], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $member))->assertStatus(403);
        $this->callOperation('DELETE', "/api/v1/profileFields/{$field->key}", headers: $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $member))->assertStatus(403);

        $this->assertSame(0, $this->stored(ProfileField::class)->where('key', 'memberMade')->count());
        $stored = $this->stored(ProfileField::class)->whereKey($field->id)->firstOrFail();
        $this->assertSame(['A sample field', null], [$stored->name, $stored->retired_at]);
    }

    public function test_a_choice_field_is_made_with_its_choices_checked_and_trimmed_and_another_type_takes_none(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $send = fn (array $body): TestResponse => $this->callOperation('POST', '/api/v1/profileFields', ['name' => 'Shops', 'visibility' => 'profile', ...$body], [...$as, 'Idempotency-Key' => 'field-'.$this->unknownId()->value]);
        $key = static fn (): string => 'shops'.bin2hex(random_bytes(4));
        $words = 'Enter 1 to 100 choices, each one line of up to 100 characters.';

        $send(['key' => $key(), 'type' => 'choice'])->assertStatus(400)->assertJsonPath('error.fields.choices', 'A Single choice or Multiple choice field needs its choices.');
        $send(['key' => $key(), 'type' => 'multipleChoice', 'choices' => []])->assertStatus(400)->assertJsonPath('error.fields.choices', $words);
        $send(['key' => $key(), 'type' => 'choice', 'choices' => array_map(strval(...), range(1, 101))])->assertStatus(400)->assertJsonPath('error.fields.choices', $words);
        $send(['key' => $key(), 'type' => 'choice', 'choices' => ['Wood', str_repeat('x', 101)]])->assertStatus(400)->assertJsonPath('error.fields', ['choices.1' => $words]);
        $send(['key' => $key(), 'type' => 'choice', 'choices' => ['Wood', "Two\nlines"]])->assertStatus(400)->assertJsonPath('error.fields', ['choices.1' => $words]);
        $send(['key' => $key(), 'type' => 'multipleChoice', 'choices' => ['Wood', 'Metal', 'WOOD ']])->assertStatus(400)->assertJsonPath('error.fields', ['choices.2' => 'You can\'t have the same choice twice.']);
        $send(['key' => $key(), 'type' => 'number', 'choices' => ['One']])->assertStatus(400)->assertJsonPath('error.fields.choices', 'Only Single choice and Multiple choice fields have choices.');
        $made = $send(['key' => $key(), 'type' => 'multipleChoice', 'choices' => [' Wood shop ', 'Metal shop']])->assertStatus(201);

        $this->assertSame(['multipleChoice', ['Wood shop', 'Metal shop']], [$made->json('type'), $made->json('choices')]);
        $this->assertSame(['Wood shop', 'Metal shop'], $this->stored(ProfileField::class)->where('key', $made->json('key'))->sole()->choices);
    }

    public function test_a_change_replaces_the_choices_whole_and_never_the_type_or_the_key(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $shops = $this->field(type: ProfileFieldType::Choice, choices: ['Wood shop', 'Metal shop']);
        $text = $this->field();
        $patch = fn (ProfileField $field, array $body): TestResponse => $this->callOperation('PATCH', "/api/v1/profileFields/{$field->key}", $body, $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as));

        $patch($shops, ['choices' => ['Metal shop', 'Laser cutting']])->assertStatus(200)->assertJsonPath('choices', ['Metal shop', 'Laser cutting'])->assertJsonPath('type', 'choice');
        $patch($shops, ['choices' => ['Wood', 'wood']])->assertStatus(400)->assertJsonPath('error.fields', ['choices.1' => 'You can\'t have the same choice twice.']);
        $patch($text, ['choices' => ['One']])->assertStatus(400)->assertJsonPath('error.fields.choices', 'Only Single choice and Multiple choice fields have choices.');
        $patch($shops, ['type' => 'text'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $patch($shops, ['key' => 'another'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['key']]]);

        $stored = $this->stored(ProfileField::class)->whereKey($shops->id)->sole();
        $this->assertSame([ProfileFieldType::Choice, ['Metal shop', 'Laser cutting']], [$stored->type, $stored->choices]);
        $this->assertNull($this->stored(ProfileField::class)->whereKey($text->id)->sole()->choices);
    }

    public function test_how_many_people_have_a_value_is_given_to_who_manages_the_fields_counted_in_the_pages_own_statement(): void
    {
        [, $manager] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        [, $viewer] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $counted = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);
        foreach ([$this->people->person(), $this->people->person()] as $person) {
            $this->setValue($person, $counted, 'Counted');
        }
        foreach ([$this->field(), $this->field(), $this->field()] as $more) {
            $this->setValue($this->people->person(), $more, 'Another');
        }
        $row = fn (array $as): array => (array) array_values(array_filter($this->listed($as, whole: true), static fn (array|string $item): bool => is_array($item) && $item['key'] === $counted->key))[0];

        $this->assertSame(2, $row($manager)['valueCount']);
        $this->assertArrayNotHasKey('valueCount', $row($viewer));
        $this->callOperation('PATCH', "/api/v1/profileFields/{$counted->key}", ['name' => 'Renamed'], $this->withRowTagOf('/api/v1/profileFields', 'key', $counted->key, $manager))->assertStatus(200)->assertJsonPath('valueCount', 2);
        $few = $this->statementsOf(fn (): TestResponse => $this->callOperation('GET', '/api/v1/profileFields?limit=2', headers: $manager)->assertStatus(200));
        $more = $this->statementsOf(fn (): TestResponse => $this->callOperation('GET', '/api/v1/profileFields?limit=20', headers: $manager)->assertStatus(200));
        $this->assertSame(18, $few, 'The statements of one page of fields.');
        $this->assertSame($few, $more, 'The page counts its fields\' values in its own statement, however many fields and values it holds.');
    }

    /**
     * The keys of every field listed to a caller, page by page.
     *
     * @param  array<string, string>  $as  The caller's headers; none for nobody.
     * @param  bool  $whole  Whether each field is given whole, rather than its key.
     * @return list<string>|list<array<string, mixed>>
     */
    private function listed(array $as, bool $whole = false): array
    {
        $listed = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/profileFields?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $items = array_values((array) $page->json('items'));
            $listed = [...$listed, ...($whole ? $items : array_map(strval(...), array_column($items, 'key')))];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $listed;
    }

    /**
     * How many statements a call sends to the database.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use (&$count): void {
            $count++;
        });
        $call();

        return $count;
    }
}
