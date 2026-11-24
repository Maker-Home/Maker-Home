<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Services\Documents\DocumentFiles;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;

/**
 * A file is reached only through its own document (docs/design.md CNT-3, SEC-19). Two guards hold it: the
 * document's files are found among that document's alone, and the files part gives a stored file only to
 * the record that owns it. Each test here fails when the first guard is taken away, whatever the second
 * does, and the first fails too when the second is taken away, so neither stands untested.
 */
final class DocumentFileOfItsDocumentTest extends DocumentsTestCase
{
    public function test_another_documents_file_is_not_found_among_a_documents_files_nor_given_through_it(): void
    {
        $document = $this->documents->document();
        [$other] = $this->documents->file($this->documents->document());
        $files = $this->app->make(DocumentFiles::class);

        $this->assertNull($files->find($document, $other->public_id));
        $given = $files->download($document, $other);
        $this->assertInstanceOf(Refusal::class, $given, 'The files part gives a stored file only to the document that owns it.');
        $this->assertSame('notFound', $given->code->value);
    }

    public function test_a_members_documents_file_is_not_found_through_an_open_document(): void
    {
        $open = $this->documents->document();
        [$file] = $this->documents->file($this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)));

        $this->callOperation('GET', '/api/v1/documents/'.$open->public_id.'/files/'.$file->public_id)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_removing_another_documents_file_through_a_document_is_not_found_and_the_file_stays(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        $first = $this->documents->document();
        $second = $this->documents->document();
        [$file] = $this->documents->file($second);

        $this->callOperation('DELETE', '/api/v1/documents/'.$first->public_id.'/files/'.$file->public_id, headers: $as)->assertStatus(404);
        $this->assertCount(1, $this->app->make(DocumentFiles::class)->of($second), 'The other document keeps its file.');
    }
}
