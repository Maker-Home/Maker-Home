<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\Documents\DocumentLocks;
use App\Enums\Catalogue\Permission;
use App\Models\Documents\Document;
use App\Services\Audit\MigrationWindow;
use App\Services\Documents\DocumentRowLocks;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Documents\CrossingDocumentLocks;

/**
 * A document that changed between what a caller saw and what they write (docs/design.md CNT-7, AGR-1, PRM-11,
 * API-26): signing is turned on only over the version the agreement manager read, by the document's tag, so a
 * version published meanwhile by someone who manages documents alone is never the one people sign; and a write that
 * passed the operation's step while the document need not be signed is refused, under the document's lock, where it
 * was made one that must be signed meanwhile, as the step would refuse it. The second is made by a change that
 * crosses: it runs once, just before the write takes the document's lock for its caller, after the check of the tag,
 * as the roles' lock is crossed in its own tests.
 */
final class DocumentChangedMeanwhileTest extends SignedDocumentsTestCase
{
    public function test_signing_is_turned_on_only_over_the_version_the_agreement_manager_read(): void
    {
        [, $agreements] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        [, $documents] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $read = $this->withTagOf(self::pathOf($document), $agreements);
        $this->publish(self::pathOf($document), ['title' => 'Rules', 'body' => "Written meanwhile.\n"], $documents)->assertStatus(201)->assertJsonPath('version', 2);

        $refused = $this->setSigning($document, ['holdsMemberships' => false, 'signatureLifetimeDays' => null], $read)->assertStatus(412);
        $refused->assertJsonPath('error.code', 'changedSinceRead')->assertJsonPath('error.message', 'Someone changed this since you opened it. Open it again and make your change there.');
        $this->assertFalse($this->stored(Document::class)->whereKey($document->id)->sole()->signing, 'Nothing is signed.');
        $this->setSigning($document, ['holdsMemberships' => false, 'signatureLifetimeDays' => null], $agreements)->assertStatus(200)->assertJsonPath('version', 2);

        // The terms of a document signed already are changed over the version read too.
        $terms = $this->withTagOf(self::pathOf($document), $agreements);
        $this->setSigning($document, ['holdsMemberships' => false, 'signatureLifetimeDays' => 30], $terms)->assertStatus(200)->assertJsonPath('signing.signatureLifetimeDays', 30);
        $this->setSigning($document, ['holdsMemberships' => false, 'signatureLifetimeDays' => 60], $terms)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame(30, $this->stored(Document::class)->whereKey($document->id)->sole()->signing_lifetime_days);
    }

    public function test_a_documents_managers_write_is_refused_where_the_document_was_made_one_that_must_be_signed_meanwhile(): void
    {
        [, $documents] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $writes = [
            'publish' => fn (string $path): TestResponse => $this->publish($path, ['title' => 'Rules', 'body' => "Over the agreement.\n"], $documents),
            'change' => fn (string $path): TestResponse => $this->callOperation('PATCH', $path, ['inMenu' => false], $this->withTagOf($path, $documents)),
            'retire' => fn (string $path): TestResponse => $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $documents)),
            'addFile' => fn (string $path): TestResponse => $this->putFile($path.'/fileNames/added.png', $this->picture(), $documents),
            'removeFile' => fn (string $path, string $fileId): TestResponse => $this->callOperation('DELETE', $path.'/files/'.$fileId, headers: $documents),
        ];

        foreach ($writes as $name => $write) {
            $document = $this->documents->document();
            [$file] = $this->documents->file($document);
            $versions = $this->rowsOf('document_versions', $document->id);
            $this->signedMeanwhile($document);

            /** @var TestResponse<Response> $response */
            $response = $write(self::pathOf($document), $file->public_id);

            $this->assertSame([403, 'permissionMissing', 'messages.documentSigning.delete', 'messages.documentSigning.edit'], [$response->getStatusCode(), $response->json('error.code'), $response->json('error.permission')], $name);
            $stored = $this->stored(Document::class)->whereKey($document->id)->sole();
            // The refused call's work is taken back whole, the crossing change with it, so nothing of it stands.
            $this->assertSame([true, null], [$stored->in_menu, $stored->retired_at], $name);
            $this->assertSame([$versions, 1], [$this->rowsOf('document_versions', $document->id), $this->rowsOf('document_files', $document->id)], "{$name} writes nothing");
        }
    }

    /**
     * Make a document one that must be signed once, just before the next write takes its lock: past the audit
     * path, inside the migration window, since a document that holds a file is never made so by an operation and
     * this one holds one so that a file can be removed.
     *
     * @param  Document  $document  The document.
     */
    private function signedMeanwhile(Document $document): void
    {
        $window = $this->app->make(MigrationWindow::class);
        $this->app->instance(DocumentLocks::class, new CrossingDocumentLocks($this->app->make(DocumentRowLocks::class), static function () use ($window, $document): void {
            $window->during(static fn (): int => DB::table('documents')->where('id', $document->id)->update(['signing' => true]));
        }));
    }
}
