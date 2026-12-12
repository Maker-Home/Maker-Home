<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * The admins who read every document read any document and its files at the one read (docs/design.md CNT-1,
 * CNT-2, CNT-3): a document as it stands with its files, and a file's bytes, whoever the document is for and
 * whether or not the admin is in its audience; a retired document with no files; and the list says which
 * documents are shown to nobody since the role their audience names was retired.
 */
final class ManagedDocumentsTest extends DocumentsTestCase
{
    public function test_an_admin_with_no_membership_reads_a_members_document_and_its_file(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentView]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), 'For members.');
        $bytes = $this->picture();
        [$file] = $this->documents->file($document, 'plan.png', $bytes);

        $read = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('body', 'For members.')->assertJsonPath('audience.set', 'goodStanding')->assertJsonPath('audienceInUse', true)
            ->assertJsonPath('files.0.id', $file->public_id)->assertJsonPath('files.0.name', 'plan.png');
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $served = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id, headers: $admin)->assertStatus(200);
        $this->assertSame($bytes, $served->streamedContent());
        $this->assertStringStartsWith('attachment;', (string) $served->headers->get('Content-Disposition'));
        $this->assertSame('no-store', $served->headers->get('Cache-Control'));
    }

    public function test_an_admin_reads_a_retired_document_with_no_files_and_a_file_of_another_document_is_not_found(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentView, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $open = $this->documents->document(null, 'For everyone.');
        [$openFile] = $this->documents->file($open);
        $other = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$otherFile] = $this->documents->file($other);
        $retired = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$retiredFile] = $this->documents->file($retired);
        $this->callOperation('DELETE', '/api/v1/documents/'.$retired->public_id, headers: $this->withTagOf('/api/v1/documents/'.$retired->public_id, $admin))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/documents/'.$open->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('audience', null)->assertJsonPath('files.0.id', $openFile->public_id);
        $this->callOperation('GET', '/api/v1/documents/'.$retired->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('files', [])->assertJsonPath('yours.mayChange', false);
        $this->assertNotNull($this->callOperation('GET', '/api/v1/documents/'.$retired->public_id, headers: $admin)->json('retiredAt'));
        $this->callOperation('GET', '/api/v1/documents/'.$retired->public_id.'/files/'.$retiredFile->public_id, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/documents/'.$open->public_id.'/files/'.$otherFile->public_id, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/documents/'.$other->public_id.'/files/'.$openFile->public_id, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/documents/'.$this->unknownId()->value, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_list_says_which_audience_names_a_role_since_retired_and_such_a_role_is_not_chosen_again(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentView, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $role = $this->role();
        $kept = $this->role();
        $forRetired = $this->documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));
        $forKept = $this->documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $kept->public_id));
        $open = $this->documents->document();
        $this->assertTrue($this->app->make(RoleService::class)->retire($role, ActedBy::system()));

        $listed = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/documents?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $admin)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $item = (array) $item;
                $listed[(string) $item['id']] = $item['audienceInUse'];
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        $this->assertSame([false, true, true], [$listed[$forRetired->public_id] ?? null, $listed[$forKept->public_id] ?? null, $listed[$open->public_id] ?? null]);
        $this->callOperation('GET', '/api/v1/documents/'.$forRetired->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('audienceInUse', false);
        $this->callOperation('PATCH', '/api/v1/documents/'.$forKept->public_id, ['audience' => ['set' => 'roleHolders', 'recordId' => $role->public_id]], $this->withTagOf('/api/v1/documents/'.$forKept->public_id, $admin))
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['audience']]]);
    }
}
