<?php

declare(strict_types=1);

namespace Tests\Feature\Directory;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\ProfileField;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The operations on the fields the organization defines (docs/design.md MEM-13, DIR-1): anyone lists those
 * in use; an admin who manages them makes one, once for one idempotency key, changes it and retires it.
 * A key is never used twice, a field only admins see is never offered in the directory, and each operation
 * refuses a field it does not declare.
 */
final class ProfileFieldOperationsTest extends DirectoryTestCase
{
    public function test_a_field_is_made_once_for_its_key_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
        $key = 'skills'.bin2hex(random_bytes(4));
        $headers = [...$as, 'Idempotency-Key' => 'field-'.$this->unknownId()->value];
        $body = ['key' => $key, 'name' => 'Skills', 'visibility' => 'profile', 'inDirectory' => true];

        $response = $this->callOperation('POST', '/api/v1/profileFields', $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', '/api/v1/profileFields', $body, $headers)->assertStatus(201);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['key', 'name', 'visibility', 'inDirectory', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $this->assertSame($response->json(), $again->json(), 'A repeat is answered with the first answer.');
        $field = $this->stored(ProfileField::class)->where('key', $key)->sole();
        $entry = DB::table('audit_entries')->where('record_kind', 'profileField')->where('record_public_id', $field->public_id)->sole();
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
        $send(['key' => $fresh, 'name' => 'Notes', 'visibility' => 'admin', 'inDirectory' => true])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['inDirectory']]]);
        $send(['key' => $fresh, 'name' => 'Odd', 'visibility' => 'roles'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['visibility']]]);
        $send(['key' => $fresh, 'name' => 'Extra', 'visibility' => 'name', 'required' => true])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['required']]]);

        $this->assertSame(0, $this->stored(ProfileField::class)->where('key', $fresh)->count());
    }

    public function test_anyone_lists_the_fields_in_use_and_a_retired_field_is_listed_nowhere_and_found_by_no_path(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
        $kept = $this->field();
        $retired = $this->field();

        $this->callOperation('DELETE', "/api/v1/profileFields/{$retired->key}", headers: $as)->assertStatus(204);

        $keys = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/profileFields?limit=200'.($cursor === null ? '' : '&cursor='.$cursor))->assertStatus(200);
            $keys = [...$keys, ...array_column((array) $page->json('items'), 'key')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $this->assertContains($kept->key, $keys);
        $this->assertNotContains($retired->key, $keys);
        $this->callOperation('DELETE', "/api/v1/profileFields/{$retired->key}", headers: $as)->assertStatus(404);
        $this->callOperation('PATCH', "/api/v1/profileFields/{$retired->key}", ['name' => 'Back'], $as)->assertStatus(404);
        $this->assertNotNull($this->stored(ProfileField::class)->whereKey($retired->id)->value('retired_at'), 'A retired field is kept, with when it was retired.');
        $this->callOperation('GET', '/api/v1/profileFields?sort=name')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    public function test_a_change_sets_what_is_sent_and_never_offers_a_field_only_admins_see_in_the_directory(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldManage]);
        $field = $this->field(ProfileFieldVisibility::Profile, inDirectory: true);
        $path = "/api/v1/profileFields/{$field->key}";

        $this->callOperation('PATCH', $path, ['name' => 'Interests', 'visibility' => 'name'], $as)->assertStatus(200)
            ->assertJsonPath('name', 'Interests')->assertJsonPath('visibility', 'name')->assertJsonPath('inDirectory', true)->assertJsonPath('key', $field->key);
        $this->callOperation('PATCH', $path, ['visibility' => 'admin'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['inDirectory']]]);
        $this->callOperation('PATCH', $path, ['visibility' => 'admin', 'inDirectory' => false], $as)->assertStatus(200)->assertJsonPath('visibility', 'admin');
        $this->callOperation('PATCH', $path, ['key' => 'another'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $this->callOperation('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $stored = $this->stored(ProfileField::class)->whereKey($field->id)->firstOrFail();
        $this->assertSame(['Interests', ProfileFieldVisibility::Admin, false], [$stored->name, $stored->visibility, $stored->in_directory]);
    }

    public function test_fields_are_made_changed_and_retired_only_by_an_admin_who_manages_them_with_a_full_token(): void
    {
        $field = $this->field();
        [, $member] = $this->member();
        [, $personal] = $this->signedIn([Permission::MembersProfileFieldManage], TokenScope::PersonalToken);
        $body = ['key' => 'memberMade', 'name' => 'No', 'visibility' => 'name'];
        $key = ['Idempotency-Key' => 'field-'.$this->unknownId()->value];

        $this->callOperation('POST', '/api/v1/profileFields', $body, [...$member, ...$key])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/profileFields', $body, [...$personal, ...$key])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/profileFields', $body, $key)->assertStatus(401);
        $this->callOperation('PATCH', "/api/v1/profileFields/{$field->key}", ['name' => 'Changed'], $member)->assertStatus(403);
        $this->callOperation('DELETE', "/api/v1/profileFields/{$field->key}", headers: $member)->assertStatus(403);

        $this->assertSame(0, $this->stored(ProfileField::class)->where('key', 'memberMade')->count());
        $stored = $this->stored(ProfileField::class)->whereKey($field->id)->firstOrFail();
        $this->assertSame(['A sample field', null], [$stored->name, $stored->retired_at]);
    }
}
