<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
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
        [$admin, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
        $key = 'skills'.bin2hex(random_bytes(4));
        $headers = [...$as, 'Idempotency-Key' => 'field-'.$this->unknownId()->value];
        $body = ['key' => $key, 'name' => 'Skills', 'visibility' => 'profile', 'inWebsiteDirectory' => true];

        $response = $this->callOperation('POST', '/api/v1/profileFields', $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', '/api/v1/profileFields', $body, $headers)->assertStatus(201);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['key', 'etag', 'name', 'visibility', 'inWebsiteDirectory', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $this->assertSame($response->json(), $again->json(), 'A repeat is answered with the first answer.');
        $field = $this->stored(ProfileField::class)->where('key', $key)->sole();
        $entry = DB::table('audit_entries')->where('record_type', 'profileField')->where('record_public_id', $field->public_id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createProfileField'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_field_is_refused_without_a_key_with_its_key_taken_with_a_field_undeclared_and_offered_in_the_directory_for_admins_alone(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
        $taken = $this->field();
        $retired = $this->field();
        $this->fields->retire($retired);
        $send = fn (array $body): TestResponse => $this->callOperation('POST', '/api/v1/profileFields', $body, [...$as, 'Idempotency-Key' => 'field-'.$this->unknownId()->value]);
        $fresh = 'fresh'.bin2hex(random_bytes(4));

        $this->callOperation('POST', '/api/v1/profileFields', ['key' => $fresh, 'name' => 'No key', 'visibility' => 'name'], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $send(['key' => $taken->key, 'name' => 'Again', 'visibility' => 'name'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $send(['key' => $retired->key, 'name' => 'Again', 'visibility' => 'name'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $send(['key' => $fresh, 'name' => 'Notes', 'visibility' => 'admin', 'inWebsiteDirectory' => true])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['inWebsiteDirectory']]]);
        $send(['key' => $fresh, 'name' => 'Odd', 'visibility' => 'roles'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['visibility']]]);
        $send(['key' => $fresh, 'name' => 'Extra', 'visibility' => 'name', 'required' => true])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['required']]]);

        $this->assertSame(0, $this->stored(ProfileField::class)->where('key', $fresh)->count());
    }

    public function test_anyone_lists_the_fields_in_use_and_a_retired_field_is_listed_nowhere_and_found_by_no_path(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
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
        [, $manager] = $this->signedIn([Permission::MembersProfileFieldManage]);
        [, $viewer] = $this->signedIn([Permission::MembersPersonView]);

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
        [, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
        $notes = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $empty = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);
        $person = $this->people->person();
        $this->setValue($person, $notes, 'An admin note');
        $this->setValue($person, $skills, 'Welding');

        foreach (['name', 'profile'] as $wider) {
            $this->callOperation('PATCH', "/api/v1/profileFields/{$notes->key}", ['visibility' => $wider], $this->withRowTagOf('/api/v1/profileFields', 'key', $notes->key, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['visibility']]]);
        }
        $this->callOperation('PATCH', "/api/v1/profileFields/{$skills->key}", ['visibility' => 'name'], $this->withRowTagOf('/api/v1/profileFields', 'key', $skills->key, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['visibility']]]);
        $this->callOperation('PATCH', "/api/v1/profileFields/{$skills->key}", ['visibility' => 'admin', 'inWebsiteDirectory' => false], $this->withRowTagOf('/api/v1/profileFields', 'key', $skills->key, $as))->assertStatus(200)->assertJsonPath('visibility', 'admin');
        $this->callOperation('PATCH', "/api/v1/profileFields/{$empty->key}", ['visibility' => 'name'], $this->withRowTagOf('/api/v1/profileFields', 'key', $empty->key, $as))->assertStatus(200)->assertJsonPath('visibility', 'name');

        $this->assertSame(ProfileFieldVisibility::Admin, $this->stored(ProfileField::class)->whereKey($notes->id)->firstOrFail()->visibility);
    }

    public function test_retiring_a_field_removes_every_value_of_it_through_the_audit_trail_and_says_how_many(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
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
        [, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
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
        $body = ['key' => 'memberMade', 'name' => 'No', 'visibility' => 'name'];
        $key = ['Idempotency-Key' => 'field-'.$this->unknownId()->value];

        $this->callOperation('POST', '/api/v1/profileFields', $body, [...$member, ...$key])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/profileFields', $body, $key)->assertStatus(401);
        $this->callOperation('PATCH', "/api/v1/profileFields/{$field->key}", ['name' => 'Changed'], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $member))->assertStatus(403);
        $this->callOperation('DELETE', "/api/v1/profileFields/{$field->key}", headers: $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $member))->assertStatus(403);

        $this->assertSame(0, $this->stored(ProfileField::class)->where('key', 'memberMade')->count());
        $stored = $this->stored(ProfileField::class)->whereKey($field->id)->firstOrFail();
        $this->assertSame(['A sample field', null], [$stored->name, $stored->retired_at]);
    }

    /**
     * The keys of every field listed to a caller, page by page.
     *
     * @param  array<string, string>  $as  The caller's headers; none for nobody.
     * @return list<string>
     */
    private function listed(array $as): array
    {
        $keys = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/profileFields?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $keys = [...$keys, ...array_map(strval(...), array_column((array) $page->json('items'), 'key'))];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $keys;
    }
}
