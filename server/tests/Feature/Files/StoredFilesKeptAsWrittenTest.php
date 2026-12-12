<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Files\StoredFile;
use App\Services\Agreements\SignatureScans;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentVersionPdfs;
use App\Services\Files\StoredFiles;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Audit\AuditPathViolation;
use App\Support\Files\OpenedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Documents\SignedDocumentsTestCase;

/**
 * A record kept as written keeps its files (docs/design.md SEC-5, SEC-17, AGR-1, AGR-2): the PDF of a version of an
 * agreement is removed neither by the files part's removal of one file nor of every file of its version, nor by
 * deleting the version, nor by retiring its document, and its bytes and digest are the same after each; and a
 * signature's scan is not removed either. Bytes are compared by their SHA-256, so a failure prints no bytes.
 */
final class StoredFilesKeptAsWrittenTest extends SignedDocumentsTestCase
{
    public function test_a_pdf_versions_file_is_never_removed_and_its_bytes_and_digest_stay_the_same(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->documents->agreement();
        $bytes = "%PDF-1.7\n".bin2hex(random_bytes(1500));
        $this->publish(self::pathOf($agreement), ['title' => 'Lathe chuck release', 'pdfBase64' => base64_encode($bytes)], $as)->assertStatus(201);
        $version = $this->current($agreement);
        $file = $this->pdfOf($version);
        $files = $this->app->make(StoredFiles::class);

        $this->assertThrows(fn (): mixed => DB::transaction(fn (): mixed => $files->remove(DocumentVersionPdfs::PURPOSE, $version, $file->public_id)), \LogicException::class, 'A file of a record kept as written is never removed.');
        $this->assertKept($file, $bytes, 'after remove()');
        $this->assertThrows(fn (): int => DB::transaction(fn (): int => $files->removeAllOf(DocumentVersionPdfs::PURPOSE, $version)), \LogicException::class, 'A file of a record kept as written is never removed.');
        $this->assertKept($file, $bytes, 'after removeAllOf()');
        $this->assertThrows(fn (): ?bool => DB::transaction(fn (): ?bool => $this->stored(DocumentVersion::class)->whereKey($version->id)->sole()->delete()), AuditPathViolation::class);
        $this->assertKept($file, $bytes, 'after deleting the version');
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->retire($agreement, ActedBy::system(), null));
        $this->assertKept($file, $bytes, 'after retiring its document');
    }

    public function test_a_signatures_scan_is_not_removed_one_by_one_or_all_at_once(): void
    {
        $agreement = $this->documents->agreement();
        $person = $this->people->withSignIn();
        [, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today(), 'nameAsSigned' => 'Rope Signer'];
        $signatureId = (string) $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/paperSignatures', $body, [...$as, 'Idempotency-Key' => 'paper-'.bin2hex(random_bytes(8))])->assertStatus(201)->json('items.0.id');
        $signature = $this->stored(AgreementSignature::class)->where('public_id', $signatureId)->sole();
        $scan = "%PDF-1.4\n".bin2hex(random_bytes(800));
        $file = new \SplTempFileObject(-1);
        $file->fwrite($scan);
        $file->rewind();
        $kept = $this->app->make(SignatureScans::class)->set($signature, $file);
        $this->assertInstanceOf(StoredFile::class, $kept);

        $files = $this->app->make(StoredFiles::class);
        $this->assertThrows(fn (): mixed => DB::transaction(fn (): mixed => $files->remove(SignatureScans::PURPOSE, $signature, $kept->public_id)), \LogicException::class, 'A file of a record kept as written is never removed.');
        $this->assertThrows(fn (): int => DB::transaction(fn (): int => $files->removeAllOf(SignatureScans::PURPOSE, $signature)), \LogicException::class, 'A file of a record kept as written is never removed.');
        $this->assertSame(1, $this->stored(StoredFile::class)->whereKey($kept->id)->count(), 'The scan stays.');
    }

    /**
     * The one PDF a version holds.
     *
     * @param  DocumentVersion  $version  The version.
     */
    private function pdfOf(DocumentVersion $version): StoredFile
    {
        return $this->stored(StoredFile::class)->where('purpose', DocumentVersionPdfs::PURPOSE)->where('owner_id', $version->id)->sole();
    }

    /**
     * That a file's record is as it was, and its bytes read back through the files part have its digest and the
     * digest of the bytes published.
     *
     * @param  StoredFile  $file  The file as it was first kept.
     * @param  string  $bytes  The bytes published.
     * @param  string  $after  After what.
     */
    private function assertKept(StoredFile $file, string $bytes, string $after): void
    {
        $now = $this->stored(StoredFile::class)->whereKey($file->id)->first();
        $this->assertNotNull($now, "The file's record stands {$after}.");
        $this->assertSame([$file->size_bytes, $file->sha256, $file->location], [$now->size_bytes, $now->sha256, $now->location], "Its record is the same {$after}.");
        $version = $this->stored(DocumentVersion::class)->whereKey($file->owner_id)->sole();
        $opened = $this->app->make(StoredFiles::class)->open(DocumentVersionPdfs::PURPOSE, $version, $file->public_id);
        $this->assertInstanceOf(OpenedFile::class, $opened, "It opens {$after}.");
        $read = '';
        foreach ($opened->parts() as $part) {
            $read .= $part;
        }
        $this->assertSame([hash('sha256', $bytes), hash('sha256', $bytes)], [hash('sha256', $read), $now->sha256], "The SHA-256 of its bytes is the one published and the one recorded {$after}.");
    }
}
