<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Memberships\Membership;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Support\Facades\DB;

/**
 * A document's text and its properties apart (docs/design.md CNT-4, CNT-7): publishing a version writes the next
 * version of the title and the body under the caller, with the document's files carried, and leaves who may
 * read it and whether it is listed as they were; changing the document changes those two and writes no
 * version, so a member outside a new audience no longer reads the document or its file, and a reader in it
 * does. Each is refused to a caller without the permission to manage documents, to a personal token, and on
 * a retired document. Its description, one line, is the document's and changing it writes no version either.
 */
final class DocumentPropertiesTest extends DocumentsTestCase
{
    public function test_a_published_version_is_the_callers_carries_the_files_and_leaves_the_audience_and_the_menu_as_they_were(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), "The first words.\n");
        [$file] = $this->documents->file($document, 'plan.png');
        $path = '/api/v1/documents/'.$document->public_id;
        $this->callOperation('PATCH', $path, ['inMenu' => false], $this->withTagOf($path, $as))->assertStatus(200);

        $published = $this->publish($path, ['title' => 'New title', 'body' => "New words.\n"], $as)->assertStatus(201);

        $published->assertJsonPath('version', 3)->assertJsonPath('title', 'New title')->assertJsonPath('audience.set', 'goodStanding')->assertJsonPath('inMenu', false)
            ->assertJsonPath('files.0.id', $file->public_id);
        $this->callOperation('GET', $path.'/versions/3', headers: $as)->assertStatus(200)->assertJsonPath('madeByPersonId', $admin->public_id)
            ->assertJsonPath('files.0.name', 'plan.png')->assertJsonMissingPath('files.0.bytesKept');
        $this->assertSame(3, $this->rowsOf('document_versions', $document->id));
    }

    public function test_a_version_sent_twice_under_one_key_is_written_once_and_not_at_all_without_a_key(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $path = '/api/v1/documents/'.$document->public_id.'/versions';
        $text = ['title' => 'Once', 'body' => "Said once.\n"];
        $headers = [...$this->withTagOf('/api/v1/documents/'.$document->public_id, $as), 'Idempotency-Key' => 'version-'.$this->unknownId()->value];

        $this->callOperation('POST', $path, $text, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->callOperation('POST', $path, $text, $headers)->assertStatus(201);
        $this->callOperation('POST', $path, $text, $headers)->assertStatus(201)->assertJsonPath('version', $first->json('version'));

        $this->assertSame(2, $this->rowsOf('document_versions', $document->id));
    }

    public function test_publishing_is_refused_to_one_who_may_only_see_every_document_a_member_a_key_without_the_permission_and_a_personal_token(): void
    {
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $path = '/api/v1/documents/'.$document->public_id;
        $text = ['title' => 'Taken over', 'body' => ''];
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $key = $this->key([Permission::MessagesDocumentView]);

        foreach ([$viewer, $member, $key] as $caller) {
            $this->publish($path, $text, $caller)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }

        $this->assertSame(1, $this->rowsOf('document_versions', $document->id));
    }

    public function test_a_document_moved_from_members_to_a_role_is_read_by_its_holders_alone_with_no_version_written(): void
    {
        $role = $this->role();
        [$holder, $asHolder] = $this->signedIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($holder, $role, null, ActedBy::system()));
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$file] = $this->documents->file($document);
        $path = '/api/v1/documents/'.$document->public_id;
        $this->callOperation('GET', $path, headers: $member)->assertStatus(200);

        $this->callOperation('PATCH', $path, ['audience' => ['set' => 'roleHolders', 'recordId' => $role->public_id]], $this->withTagOf($path, $as))->assertStatus(200)
            ->assertJsonPath('audience.record.id', $role->public_id)->assertJsonPath('version', 2);

        $this->callOperation('GET', $path, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', $path.'/files/'.$file->public_id, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', $path, headers: $asHolder)->assertStatus(200)->assertJsonPath('audience.set', 'roleHolders');
        $this->callOperation('GET', $path.'/files/'.$file->public_id, headers: $asHolder)->assertStatus(200);
        $this->assertSame(2, $this->rowsOf('document_versions', $document->id), 'The document and its file, and no third version.');
        $entry = DB::table('audit_entries')->where('record_type', 'document')->where('record_public_id', $document->public_id)->where('operation_id', 'changeDocument')->sole();
        $this->assertSame('updated', $entry->action);
    }

    public function test_listing_alone_writes_no_version_and_changes_no_reader_and_a_title_is_refused(): void
    {
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $path = '/api/v1/documents/'.$document->public_id;

        $this->callOperation('PATCH', $path, ['inMenu' => false], $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('inMenu', false)->assertJsonPath('audience.set', 'goodStanding');
        $this->callOperation('PATCH', $path, ['title' => 'Renamed'], $this->withTagOf($path, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['title']]]);
        $this->callOperation('PATCH', $path, ['inMenu' => 'no'], $this->withTagOf($path, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['inMenu']]]);

        $this->callOperation('GET', $path, headers: $member)->assertStatus(200)->assertJsonPath('inMenu', false);
        $this->callOperation('GET', $path, headers: $lapsed)->assertStatus(403);
        $this->assertSame(1, $this->rowsOf('document_versions', $document->id));
    }

    public function test_a_description_is_kept_on_the_document_without_its_end_spaces_and_changing_it_writes_no_version(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);

        $made = $this->callOperation('POST', '/api/v1/documents', ['title' => 'Prusa Slicer', 'description' => '  The program that prepares a model for the printer. ', 'body' => '', 'audience' => null], [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('description', 'The program that prepares a model for the printer.');
        $path = '/api/v1/documents/'.$made->json('id');
        $key = (int) DB::table('documents')->where('public_id', $made->json('id'))->value('id');

        $this->callOperation('PATCH', $path, ['description' => 'Slices a model for the printer.'], $this->withTagOf($path, $as))->assertStatus(200)
            ->assertJsonPath('description', 'Slices a model for the printer.')->assertJsonPath('version', 1);
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('description', 'Slices a model for the printer.')->assertJsonPath('title', 'Prusa Slicer');
        $this->assertSame(1, $this->rowsOf('document_versions', $key), 'A description is the document\'s, not a version\'s.');
        $this->callOperation('PATCH', $path, ['description' => ''], $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('description', '');
    }

    public function test_a_description_with_a_line_feed_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $before = DB::table('documents')->count();

        $this->callOperation('POST', '/api/v1/documents', ['title' => 'Two lines', 'description' => "One line\nand another", 'body' => '', 'audience' => null], [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['description']]]);

        $this->assertSame($before, DB::table('documents')->count());
    }

    public function test_a_description_over_two_hundred_characters_is_refused_and_the_document_kept_as_it_was(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $path = '/api/v1/documents/'.$document->public_id;

        $this->callOperation('PATCH', $path, ['description' => str_repeat('a', 201)], $this->withTagOf($path, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['description']]]);
        $this->callOperation('PATCH', $path, ['description' => str_repeat('a', 200)], $this->withTagOf($path, $as))->assertStatus(200);

        $this->assertSame(str_repeat('a', 200), DB::table('documents')->where('id', $document->id)->value('description'));
    }

    public function test_changing_a_document_is_refused_to_the_same_callers_and_on_a_retired_document(): void
    {
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $path = '/api/v1/documents/'.$document->public_id;
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $key = $this->key([Permission::MessagesDocumentView]);

        foreach ([$viewer, $member, $key] as $caller) {
            $this->callOperation('PATCH', $path, ['audience' => null], $this->withTagOf($path, $caller))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->callOperation('GET', $path)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $as))->assertStatus(200);
        $this->callOperation('PATCH', $path, ['audience' => null], $this->withTagOf($path, $as))->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');

        $this->assertNotNull(DB::table('documents')->where('id', $document->id)->value('audience_set'), 'The document is for members still.');
    }
}
