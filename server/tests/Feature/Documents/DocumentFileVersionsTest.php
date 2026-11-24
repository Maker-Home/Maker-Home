<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Support\Facades\DB;

/**
 * A document's files are inside its versions (docs/design.md CNT-4): putting, replacing or removing a file is
 * a change to the document, kept as a version with who made it; every version lists the files the document held
 * then by name, type and size; and the bytes of a file since replaced or removed are not kept, which each
 * version that held it says. Retiring a document that held files takes them off in a version of its own.
 */
final class DocumentFileVersionsTest extends DocumentsTestCase
{
    public function test_putting_replacing_and_removing_a_file_each_make_a_version_with_who_did_it_and_the_files_then(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), "The words.\n");
        $path = '/api/v1/documents/'.$document->public_id;
        $first = $this->picture();
        $second = $this->picture().'and more';

        $hall = (string) $this->putFile($path.'/fileNames/hall.png', $first, $as)->assertStatus(200)->json('id');
        $this->putFile($path.'/fileNames/notes.txt', "Bring a lamp.\n", $as)->assertStatus(200);
        $this->putFile($path.'/fileNames/hall.png', $second, $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('id', $hall);
        $notes = (string) $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $as)->json('files.1.id');
        $this->callOperation('DELETE', $path.'/files/'.$notes, headers: $as)->assertStatus(204);

        $versions = $this->callOperation('GET', $path.'/versions', headers: $as)->assertStatus(200)->assertJsonCount(5, 'items');
        $this->assertSame([1, 2, 3, 4, 5], array_column((array) $versions->json('items'), 'number'));
        $this->assertSame([null, $admin->public_id, $admin->public_id, $admin->public_id, $admin->public_id], array_column((array) $versions->json('items'), 'madeByPersonId'));
        foreach ((array) $versions->json('items') as $version) {
            $this->assertSame("The words.\n", ((array) $version)['body'], 'A change of a file keeps what the page says.');
        }
        $files = array_map(static fn (mixed $version): array => array_map(static fn (mixed $file): array => [((array) $file)['name'], ((array) $file)['sizeBytes'], ((array) $file)['bytesKept']], (array) ((array) $version)['files']), (array) $versions->json('items'));
        $this->assertSame([
            [],
            [['hall.png', strlen($first), false]],
            [['hall.png', strlen($first), false], ['notes.txt', 14, false]],
            [['hall.png', strlen($second), true], ['notes.txt', 14, false]],
            [['hall.png', strlen($second), true]],
        ], $files, 'Each version lists the files then, and only the bytes the page still holds are kept.');
        $this->callOperation('GET', $path.'/versions/2', headers: $as)->assertStatus(200)
            ->assertJsonPath('files.0.id', $hall)->assertJsonPath('files.0.type', 'png')->assertJsonPath('files.0.bytesKept', false);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $as)->assertStatus(200)->assertJsonPath('version', 5)->assertJsonCount(1, 'files');
        $this->assertSame(1, DB::table('stored_files')->where('purpose', 'documentFile')->where('owner_id', $document->id)->count(), 'Only the bytes the page holds now are kept.');
    }

    public function test_retiring_a_document_that_held_files_takes_them_off_in_a_version_of_its_own_and_one_with_none_writes_none(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        $withFiles = $this->documents->document();
        $this->documents->file($withFiles, 'map.png');
        $bare = $this->documents->document();

        $this->callOperation('DELETE', '/api/v1/documents/'.$withFiles->public_id, headers: $this->withTagOf('/api/v1/documents/'.$withFiles->public_id, $as))->assertStatus(200)->assertJsonPath('version', 3)->assertJsonPath('files', []);
        $this->callOperation('DELETE', '/api/v1/documents/'.$bare->public_id, headers: $this->withTagOf('/api/v1/documents/'.$bare->public_id, $as))->assertStatus(200)->assertJsonPath('version', 1);

        $this->callOperation('GET', '/api/v1/documents/'.$withFiles->public_id.'/versions/2', headers: $as)->assertStatus(200)
            ->assertJsonPath('files.0.name', 'map.png')->assertJsonPath('files.0.bytesKept', false)->assertJsonPath('madeByPersonId', null);
        $this->callOperation('GET', '/api/v1/documents/'.$withFiles->public_id.'/versions/3', headers: $as)->assertStatus(200)
            ->assertJsonPath('files', [])->assertJsonPath('madeByPersonId', $admin->public_id);
    }

    public function test_a_file_refused_or_put_on_a_retired_document_makes_no_version(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $path = '/api/v1/documents/'.$document->public_id.'/fileNames/';

        $this->putFile($path.'program.bin', "MZ\x90\x00\x03\x00\x00\x00".random_bytes(200), $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $afterRefused = $this->rowsOf('document_versions', $document->id);
        $this->callOperation('DELETE', '/api/v1/documents/'.$document->public_id, headers: $this->withTagOf('/api/v1/documents/'.$document->public_id, $as))->assertStatus(200);
        $this->putFile($path.'late.png', $this->picture(), $as)->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');

        $this->assertSame([1, 1], [$afterRefused, $this->rowsOf('document_versions', $document->id)]);
    }
}
