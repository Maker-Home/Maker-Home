<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Memberships\Membership;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A retired document at its public reads (docs/design.md SEC-10, CNT-1, CNT-3): a caller who does not read every
 * document is refused naming `messages.document.view`. A caller who reads every document reads it. Its
 * files are gone with its retirement, so a file of it is not found to everyone, and so is an id that names
 * no document. Who may be given a document is a permission,
 * so this part has its full set.
 */
final class RetiredDocumentRefusedTest extends DocumentsTestCase
{
    public function test_a_retired_document_is_refused_naming_the_permission_and_read_by_one_who_reads_every_document(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$file] = $this->documents->file($document);
        $path = '/api/v1/documents/'.$document->public_id;
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $admin))->assertStatus(200);

        foreach (['a visitor' => [], 'a member in the set' => $good] as $who => $headers) {
            $this->callOperation('GET', $path, headers: $headers)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MessagesDocumentView->value);
        }
        $this->callOperation('GET', $path, headers: $admin)->assertStatus(200)->assertJsonPath('id', $document->public_id);
        foreach ([[], $good] as $headers) {
            $this->callOperation('GET', $path.'/files/'.$file->public_id, headers: $headers)->assertStatus(403)->assertJsonPath('error.permission', Permission::MessagesDocumentView->value);
        }
        $this->callOperation('GET', $path.'/files/'.$file->public_id, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach ([[], $good, $admin] as $headers) {
            $this->callOperation('GET', '/api/v1/documents/'.$this->unknownId()->value, headers: $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
    }
}
