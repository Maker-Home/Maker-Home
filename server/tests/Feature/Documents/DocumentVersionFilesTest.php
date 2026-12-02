<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Memberships\Membership;
use App\Services\Audit\MigrationWindow;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A version keeps its files whole (docs/design.md CNT-4, CNT-3, SEC-10, SEC-62): putting, replacing and removing a
 * file and retiring the document each leave every earlier version reading the bytes it held, byte for byte,
 * through the version, as an attachment that is not stored, whatever the document holds now. A stored file a
 * version lists cannot leave the database. The version is judged before its files are told: an id that names no
 * file of it is refused as the version is to a caller who may not read it, and is not found only to one who may.
 */
final class DocumentVersionFilesTest extends DocumentsTestCase
{
    public function test_put_replace_remove_and_retire_each_leave_every_version_reading_the_bytes_it_held(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        $document = $this->documents->document();
        $path = '/api/v1/documents/'.$document->public_id;
        $first = $this->picture();
        $second = $this->picture();
        $notes = "Bring a lamp.\n";

        $hall = (string) $this->putFile($path.'/fileNames/hall.png', $first, $as)->assertStatus(200)->json('id');
        $note = (string) $this->putFile($path.'/fileNames/notes.txt', $notes, $as)->assertStatus(200)->json('id');
        $this->putFile($path.'/fileNames/hall.png', $second, $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('id', $hall);
        $this->callOperation('DELETE', $path.'/files/'.$note, headers: $as)->assertStatus(204);
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $as))->assertStatus(200);

        // Versions: 1 made, 2 hall put, 3 notes put, 4 hall replaced, 5 notes removed, 6 retired with no file.
        $held = [
            2 => [$hall => $first],
            3 => [$hall => $first, $note => $notes],
            4 => [$hall => $second, $note => $notes],
            5 => [$hall => $second],
        ];
        foreach ($held as $number => $files) {
            foreach ($files as $id => $bytes) {
                $read = $this->callOperation('GET', "{$path}/versions/{$number}/files/{$id}", headers: $as)->assertStatus(200)
                    ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store');
                $this->assertStringStartsWith('attachment;', (string) $read->headers->get('Content-Disposition'));
                $this->assertSame(hash('sha256', $bytes), hash('sha256', (string) $read->streamedContent()), "Version {$number} reads the bytes it held of {$id}.");
            }
        }
        $this->callOperation('GET', "{$path}/versions/2/files/{$note}", headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', "{$path}/versions/6/files/{$hall}", headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_database_refuses_to_delete_a_stored_file_a_version_lists(): void
    {
        $document = $this->documents->document();
        [$file] = $this->documents->file($document, 'hall.png');
        $listed = (int) DB::table('document_version_files')->where('document_file', $file->public_id)->value('stored_file_id');

        $this->expectException(QueryException::class);
        $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('stored_files')->where('id', $listed)->delete());
    }

    public function test_an_id_of_no_file_is_refused_as_the_version_is_and_not_found_only_to_a_caller_given_the_version(): void
    {
        [, $asMember] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $asOutsider] = $this->signedIn();
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$file] = $this->documents->file($document, 'hall.png');
        $path = '/api/v1/documents/'.$document->public_id.'/versions/2/files/';
        $other = $this->documents->file($this->documents->document(), 'other.png')[0]->public_id;

        foreach ([$file->public_id, $other, $this->unknownId()->value] as $id) {
            $this->callOperation('GET', $path.$id, headers: $asOutsider)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        }
        $this->callOperation('GET', $path.$file->public_id, headers: $asMember)->assertStatus(200);
        $this->callOperation('GET', $path.$other, headers: $asMember)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', $path.$this->unknownId()->value, headers: $asMember)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }
}
