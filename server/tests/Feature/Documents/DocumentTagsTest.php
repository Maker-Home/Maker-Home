<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Models\Documents\Document;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The five writes that change a document, or act on the text a person read, take its tag (docs/design.md API-26,
 * CNT-4, CNT-7): each made from a tag another caller's save has moved past is refused `changedSinceRead` and
 * changes nothing, and each made from the tag it was read with answers the document with its new tag. A file is
 * added to a document's set of files at a new name, and taken from it, with no tag, and a tag sent to either is
 * not looked at; a file put at a name the document already has replaces what was shown, and takes its tag.
 */
final class DocumentTagsTest extends SignedDocumentsTestCase
{
    public function test_each_write_that_changes_a_document_is_refused_from_a_stale_tag_and_changes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $writes = [
            'changeDocument' => fn (string $path, array $headers): TestResponse => $this->callOperation('PATCH', $path, ['inMenu' => false], $headers),
            'publishDocumentVersion' => fn (string $path, array $headers): TestResponse => $this->publish($path, ['title' => 'Rules', 'body' => "Stale words.\n"], $headers),
            'retireDocument' => fn (string $path, array $headers): TestResponse => $this->callOperation('DELETE', $path, headers: $headers),
            'setDocumentSigning' => fn (string $path, array $headers): TestResponse => $this->callOperation('PUT', $path.'/signing', ['holdsMemberships' => false, 'signatureLifetimeDays' => 30], $headers),
            'clearDocumentSigning' => fn (string $path, array $headers): TestResponse => $this->callOperation('DELETE', $path.'/signing', headers: $headers),
        ];

        foreach ($writes as $name => $write) {
            $document = $name === 'clearDocumentSigning' ? $this->documents->agreement() : $this->documents->document();
            $path = self::pathOf($document);
            $read = $this->withTagOf($path, $as);
            $this->publish($path, ['title' => 'Rules', 'body' => "Written meanwhile.\n"], $as)->assertStatus(201);
            $stored = $this->stored(Document::class)->whereKey($document->id)->sole()->getAttributes();
            $versions = $this->rowsOf('document_versions', $document->id);

            /** @var TestResponse<Response> $refused */
            $refused = $write($path, $read);

            $this->assertSame([412, 'changedSinceRead'], [$refused->getStatusCode(), $refused->json('error.code')], $name);
            $this->assertSame($stored, $this->stored(Document::class)->whereKey($document->id)->sole()->getAttributes(), "{$name} changes nothing");
            $this->assertSame($versions, $this->rowsOf('document_versions', $document->id), "{$name} writes no version");

            /** @var TestResponse<Response> $made */
            $made = $write($path, $this->withTagOf($path, $as));
            $this->assertContains($made->getStatusCode(), [200, 201], $name);
            $this->assertSame($made->json('etag'), $this->callOperation('GET', $path, headers: $as)->json('etag'), "{$name} answers the document with the tag its read now gives");
        }
    }

    public function test_a_file_is_added_to_a_document_and_taken_from_it_with_no_tag(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $path = self::pathOf($document);

        $added = $this->putFile($path.'/fileNames/plan.png', $this->picture(), $as)->assertStatus(200);
        // A tag sent to a write that takes none is not looked at, as HTTP's servers commonly do.
        $this->callOperation('DELETE', $path.'/files/'.$added->json('id'), headers: [...$as, 'If-Match' => '*'])->assertStatus(204);

        $this->assertSame([], $this->callOperation('GET', $path, headers: $as)->json('files'));
    }

    public function test_a_file_put_at_a_name_the_document_has_takes_its_tag_and_one_at_a_new_name_takes_none(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $path = self::pathOf($document);
        $this->putFile($path.'/fileNames/plan.png', $this->picture(), $as)->assertStatus(200);
        $read = $this->withTagOf($path, $as);
        $this->publish($path, ['title' => 'Rules', 'body' => "Written meanwhile.\n"], $as)->assertStatus(201);
        $versions = $this->rowsOf('document_versions', $document->id);

        $this->putFile($path.'/fileNames/plan.png', $this->picture(), $as)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
        $this->putFile($path.'/fileNames/plan.png', $this->picture(), $read)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame($versions, $this->rowsOf('document_versions', $document->id), 'Nothing was replaced.');

        $this->putFile($path.'/fileNames/plan.png', $this->picture(), $this->withTagOf($path, $as))->assertStatus(200);
        $this->putFile($path.'/fileNames/other.png', $this->picture(), $as)->assertStatus(200);
        $this->assertSame($versions + 2, $this->rowsOf('document_versions', $document->id));
    }
}
