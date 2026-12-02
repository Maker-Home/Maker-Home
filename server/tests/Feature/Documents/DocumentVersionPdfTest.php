<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Documents\DocumentBodyFormat;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Files\StoredFile;
use App\Services\Documents\DocumentBook;
use App\Services\Documents\DocumentVersionPdfs;
use App\Support\ActedBy;
use App\Support\Files\FilesSettings;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * A version of an agreement given as a PDF (docs/design.md AGR-1, AGR-2, CNT-7, SEC-17): sent in base64 inside the
 * one publish in place of the body, written as a version of format `pdf` with an empty body and its one stored
 * file, or not at all; refused as malformed where it is not exactly one of the two or not base64, and as a file
 * refused where its bytes are not a PDF or are too many, and undone where no storage plugin can keep it or a
 * write after it fails, leaving no row, no entry and no object at the storage plugin; taken only on an agreement and only by
 * whoever manages agreements, a key among them; the same PDF and title again writing nothing; its bytes carried
 * by nothing but the request and the stored file; answered by every read of a version, in a fixed number of
 * statements; and read itself by exactly who reads the version. An agreement standing at a PDF is not made one
 * that need not be signed. The tests that publish at the size limit, which each take some seconds, are in the
 * group `slow`. Bytes are compared by their SHA-256, so a failure prints no bytes.
 */
final class DocumentVersionPdfTest extends SignedDocumentsTestCase
{
    /** The title the tests give a version, in words no sample uses. */
    private const string TITLE = 'Quarry rope release';

    public function test_a_pdf_writes_one_version_of_format_pdf_with_its_one_file_and_its_bytes_read_back_have_the_digest_answered(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $bytes = $this->pdfBytes(5000);

        $published = $this->publishPdf($agreement, self::TITLE, $bytes, $as)->assertStatus(201)
            ->assertJsonPath('version', 2)->assertJsonPath('title', self::TITLE)->assertJsonPath('bodyFormat', 'pdf')->assertJsonPath('body', '');
        $this->assertSame(['sizeBytes' => 5000, 'sha256' => hash('sha256', $bytes)], ApiTestCase::withoutTags($published->json('pdf')), 'The size and the SHA-256 of the decoded bytes are answered.');

        $version = $this->current($agreement);
        $this->assertSame([2, DocumentBodyFormat::Pdf, '', self::TITLE], [$version->number, $version->body_format, $version->body, $version->title]);
        $file = $this->stored(StoredFile::class)->where('purpose', DocumentVersionPdfs::PURPOSE)->where('owner_id', $version->id)->sole();
        $this->assertSame([5000, hash('sha256', $bytes), null], [$file->size_bytes, $file->sha256, $file->encrypted_key], 'Kept unencrypted with the digest of its plain bytes.');
        $this->assertSame(0, $this->rowsOf('document_files', $agreement->id), 'No document file.');

        $read = $this->callOperation('GET', self::pathOf($agreement).'/versions/2/pdf')->assertStatus(200);
        $this->assertSame(hash('sha256', $bytes), hash('sha256', (string) $read->streamedContent()), 'The SHA-256 of the bytes read back is the one answered.');
    }

    public function test_both_fields_neither_and_text_that_is_not_base64_are_refused_beside_the_field(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $path = self::pathOf($agreement);
        $base64 = base64_encode($this->pdfBytes(300));

        $this->assertSame('Give the text or a PDF, not both.', $this->refusedField($this->publish($path, ['title' => self::TITLE, 'body' => "Text.\n", 'pdfBase64' => $base64], $as), 'pdfBase64'));
        $this->assertSame('Give the text, a PDF or a web address.', $this->refusedField($this->publish($path, ['title' => self::TITLE], $as), 'body'));
        foreach (['outside the alphabet' => '%PDF'.substr($base64, 4), 'url-safe alphabet' => strtr($base64, '+/', '-_').'-_-_', 'no padding' => rtrim(base64_encode('%PDF-1.7 x'), '='), 'padding inside' => 'JVBE=Rk0'] as $why => $text) {
            $this->assertSame('This is not a PDF in base64.', $this->refusedField($this->publish($path, ['title' => self::TITLE, 'pdfBase64' => $text], $as), 'pdfBase64'), $why);
        }
        $this->assertSame(1, $this->rowsOf('document_versions', $agreement->id), 'Nothing refused is written.');
    }

    #[Group('slow')]
    public function test_text_longer_than_the_base64_of_the_limit_is_refused_as_malformed(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);

        $refused = $this->publish(self::pathOf($agreement), ['title' => self::TITLE, 'pdfBase64' => str_repeat('A', DocumentVersionPdfs::BASE64_MAX + 4)], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertNotNull($refused->json('error.fields.pdfBase64'));
        $this->assertSame(1, $this->rowsOf('document_versions', $agreement->id));
    }

    public function test_bytes_that_are_not_a_pdf_are_refused_and_leave_no_version_no_file_and_no_announcement(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $before = $this->leftBy($agreement);

        $refused = $this->publish(self::pathOf($agreement), ['title' => self::TITLE, 'pdfBase64' => base64_encode('GIF89a'.bin2hex(random_bytes(200)))], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'fileRefused')->assertJsonPath('error.message', 'An agreement\'s PDF must be a PDF file of up to 5 MB.');
        $this->assertNotNull($refused->json('error.fields.pdfBase64'), 'The refusal names the field.');
        $this->assertSame($before, $this->leftBy($agreement), 'No version, no audit entry, no stored file and no announcement.');
    }

    public function test_a_pdf_is_refused_when_no_storage_plugin_can_keep_it_and_leaves_nothing(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $before = $this->leftBy($agreement);
        $named = $this->settings->text(FilesSettings::PLUGIN);
        $this->settings->set(FilesSettings::PLUGIN, 'NotInUse'.$this->ids->next()->value);
        try {
            $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(900), $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        } finally {
            $this->settings->set(FilesSettings::PLUGIN, $named);
        }
        $this->assertSame($before, $this->leftBy($agreement), 'No version, no row, no entry, no announcement and no object.');
    }

    public function test_a_failure_after_the_file_is_kept_undoes_the_version_and_removes_the_object_at_the_storage_plugin(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $before = $this->leftBy($agreement);
        $this->app->instance(HookAnnouncer::class, new class implements HookAnnouncer
        {
            /**
             * Fail, as a write after the file was kept may.
             *
             * @param  HookName  $hook  The hook.
             * @param  array<string, mixed>  $about  What it is about.
             * @param  list<string>  $changedFields  The fields changed.
             *
             * @throws \RuntimeException Always.
             */
            #[\Override]
            public function announce(HookName $hook, array $about, array $changedFields = []): void
            {
                throw new \RuntimeException('The announcement could not be written.');
            }
        });

        $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(900), $as)->assertStatus(500);
        $this->app->forgetInstance(HookAnnouncer::class);
        $this->assertSame($before, $this->leftBy($agreement), 'No version, no row, no entry, no announcement and no object.');
    }

    public function test_an_empty_pdf_is_refused_beside_the_field_and_a_stale_tag_leaves_nothing(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $stale = $this->withTagOf(self::pathOf($agreement), $as);
        $this->publish(self::pathOf($agreement), ['title' => self::TITLE, 'body' => "Moved on.\n"], $as)->assertStatus(201);
        $before = $this->leftBy($agreement);

        $this->assertNotNull($this->refusedField($this->publish(self::pathOf($agreement), ['title' => self::TITLE, 'pdfBase64' => ''], $as), 'pdfBase64'));
        $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(900), $stale)->assertStatus(412);
        $this->assertSame($before, $this->leftBy($agreement), 'Nothing refused is written.');
    }

    #[Group('slow')]
    public function test_bytes_one_past_the_limit_are_refused_and_bytes_at_it_are_taken(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $before = $this->leftBy($agreement);

        $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(DocumentVersionPdfs::MAX_BYTES + 1), $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->assertSame($before, $this->leftBy($agreement), 'Nothing is left of a refused publish.');
        $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(DocumentVersionPdfs::MAX_BYTES), $as)->assertStatus(201)->assertJsonPath('pdf.sizeBytes', DocumentVersionPdfs::MAX_BYTES);
    }

    public function test_a_pdf_is_refused_on_a_document_that_need_not_be_signed_on_a_retired_one_and_to_a_manager_of_documents_alone(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [, $documentsAlone] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $page = $this->documents->document();
        $retired = $this->documents->agreement();
        $agreement = $this->documents->agreement();
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentBook::class)->retire($retired, ActedBy::system(), null));

        $this->publishPdf($page, self::TITLE, $this->pdfBytes(400), $as)->assertStatus(409)->assertJsonPath('error.code', 'documentNotAgreement')
            ->assertJsonPath('error.message', 'Only an agreement can be a PDF. Require signing first.');
        $this->publishPdf($retired, self::TITLE, $this->pdfBytes(400), $as)->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');
        $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(400), $documentsAlone)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        foreach ([$page, $retired, $agreement] as $document) {
            $this->assertSame(1, $this->rowsOf('document_versions', $document->id), 'Nothing refused is written.');
        }
    }

    public function test_an_integration_key_with_the_permission_publishes_a_pdf_and_the_version_names_it(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->documents->agreement();

        $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(700), KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('bodyFormat', 'pdf');
        $version = $this->current($agreement);
        $this->assertSame([DocumentBodyFormat::Pdf, null, $made->key->id], [$version->body_format, $version->made_by_person_id, $version->made_by_integration_key_id]);
    }

    public function test_a_repeat_with_the_same_key_gives_the_first_answer_and_writes_nothing(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $headers = [...$this->withTagOf(self::pathOf($agreement), $as), 'Idempotency-Key' => 'pdf-'.bin2hex(random_bytes(8))];
        $body = ['title' => self::TITLE, 'pdfBase64' => base64_encode($this->pdfBytes(900))];

        $first = $this->callOperation('POST', self::pathOf($agreement).'/versions', $body, $headers)->assertStatus(201);
        $before = $this->leftBy($agreement);
        $second = $this->callOperation('POST', self::pathOf($agreement).'/versions', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $this->assertSame($before, $this->leftBy($agreement), 'The repeat writes nothing.');
    }

    public function test_the_same_bytes_and_title_write_nothing_other_bytes_or_title_write_a_version_and_text_after_a_pdf_is_a_version(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $bytes = $this->pdfBytes(1200);

        $this->publishPdf($agreement, self::TITLE, $bytes, $as)->assertStatus(201)->assertJsonPath('version', 2);
        $before = $this->leftBy($agreement);
        $this->publishPdf($agreement, self::TITLE, $bytes, $as)->assertStatus(201)->assertJsonPath('version', 2);
        $this->assertSame($before, $this->leftBy($agreement), 'The same PDF and title write nothing.');
        $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(1200), $as)->assertStatus(201)->assertJsonPath('version', 3);
        $this->publishPdf($agreement, 'Quarry rope release, second', $this->pdfBytes(1200), $as)->assertStatus(201)->assertJsonPath('version', 4);
        $this->publish(self::pathOf($agreement), ['title' => 'Quarry rope release, second', 'body' => ''], $as)->assertStatus(201)
            ->assertJsonPath('version', 5)->assertJsonPath('bodyFormat', 'markdown')->assertJsonPath('pdf', null);
    }

    public function test_neither_the_bytes_nor_their_base64_are_kept_anywhere_but_the_stored_file_after_a_publish_or_a_refusal(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $agreement = $this->documents->agreement();
        $page = $this->documents->document();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $taken = $this->pdfBytes(4000);
        $notAgreement = $this->pdfBytes(4000);
        $notPdf = 'PK'.bin2hex(random_bytes(2000));

        $answers = [
            $this->publishPdf($agreement, self::TITLE, $taken, $as)->assertStatus(201),
            $this->publishPdf($page, self::TITLE, $notAgreement, $as)->assertStatus(409),
            $this->publish(self::pathOf($agreement), ['title' => self::TITLE, 'pdfBase64' => base64_encode($notPdf)], $as)->assertStatus(422),
        ];

        $logged = json_encode($log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        foreach (['taken' => $taken, 'not an agreement' => $notAgreement, 'not a PDF' => $notPdf] as $which => $bytes) {
            foreach (['bytes' => substr($bytes, 1000, 48), 'base64' => substr(base64_encode($bytes), 1200, 64)] as $form => $run) {
                $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'idempotency_keys', 'hook_outbox', 'jobs', 'document_versions', 'stored_files'], $run), "No table holds a run of the {$form} {$which}.");
                $this->assertFalse(str_contains($logged, $run), "The log holds no run of the {$form} {$which}.");
                foreach ($answers as $answer) {
                    $this->assertFalse(str_contains((string) $answer->getContent(), $run), "No answer holds a run of the {$form} {$which}.");
                }
            }
        }
    }

    public function test_the_reads_answer_the_pdf_of_each_version_and_null_for_text_in_a_fixed_number_of_statements(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $few = $this->documents->agreement();
        $many = $this->documents->agreement();
        $first = $this->pdfBytes(600);
        $this->publishPdf($few, self::TITLE, $first, $as)->assertStatus(201);
        foreach (range(1, 4) as $round) {
            $this->publishPdf($many, self::TITLE, $this->pdfBytes(600 + $round), $as)->assertStatus(201);
            $this->publish(self::pathOf($many), ['title' => self::TITLE, 'body' => "Round {$round}.\n"], $as)->assertStatus(201);
        }
        $this->publishPdf($many, self::TITLE, $this->pdfBytes(900), $as)->assertStatus(201)->assertJsonPath('version', 10);

        $this->callOperation('GET', self::pathOf($few))->assertStatus(200)->assertJsonPath('bodyFormat', 'pdf')->assertJsonPath('pdf', ['sizeBytes' => 600, 'sha256' => hash('sha256', $first)]);
        $this->callOperation('GET', self::pathOf($few).'/versions/1')->assertStatus(200)->assertJsonPath('bodyFormat', 'markdown')->assertJsonPath('pdf', null);
        $this->callOperation('GET', self::pathOf($few).'/versions/2')->assertStatus(200)->assertJsonPath('bodyFormat', 'pdf')->assertJsonPath('pdf.sha256', hash('sha256', $first));
        $listed = (array) $this->callOperation('GET', self::pathOf($many).'/versions?limit=100')->assertStatus(200)->json('items');
        $this->assertSame(['markdown', 'pdf', 'markdown', 'pdf', 'markdown', 'pdf', 'markdown', 'pdf', 'markdown', 'pdf'], array_column($listed, 'bodyFormat'));
        $this->assertSame([null, 601, null, 602, null, 603, null, 604, null, 900], array_map(static fn (array $row): ?int => is_array($row['pdf']) ? $row['pdf']['sizeBytes'] : null, $listed));
        $this->callOperation('GET', '/api/v1/documents?limit=100')->assertStatus(200)->assertJsonMissingPath('items.0.pdf');

        $this->assertSame(
            $this->statementsOf(fn (): TestResponse => $this->callOperation('GET', self::pathOf($few).'/versions?limit=100')->assertStatus(200)),
            $this->statementsOf(fn (): TestResponse => $this->callOperation('GET', self::pathOf($many).'/versions?limit=100')->assertStatus(200)),
            'A list of two versions and of ten reads as many statements.',
        );
    }

    public function test_a_signature_requests_agreement_answers_the_pdf_it_asks(): void
    {
        $agreement = $this->documents->agreement();
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView, Permission::MembersPersonView]);
        $bytes = $this->pdfBytes(800);
        $this->publishPdf($agreement, self::TITLE, $bytes, $as)->assertStatus(201);
        $person = $this->people->withSignIn();

        $made = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/signatureRequests', ['documentId' => $agreement->public_id, 'delivery' => 'code'], [...$as, 'Idempotency-Key' => 'pdf-request-'.bin2hex(random_bytes(8))])->assertStatus(201)
            ->assertJsonPath('agreement.bodyFormat', 'pdf')->assertJsonPath('agreement.pdf', ['sizeBytes' => 800, 'sha256' => hash('sha256', $bytes)]);
        $this->callOperation('GET', '/api/v1/signatureRequests/'.$made->json('id').'?secret='.urlencode((string) $made->json('secret')))->assertStatus(200)
            ->assertJsonPath('agreement.versionNumber', 2)->assertJsonPath('agreement.bodyFormat', 'pdf')->assertJsonPath('agreement.pdf.sizeBytes', 800);
    }

    public function test_the_pdf_is_read_by_whoever_reads_the_agreement_retired_or_not_as_an_attachment_and_not_found_for_text_or_no_version(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        [, $reader] = $this->signedIn([Permission::MessagesDocumentView]);
        $agreement = $this->documents->agreement();
        $retired = $this->documents->agreement();
        $bytes = $this->pdfBytes(1500);
        $this->publishPdf($agreement, self::TITLE, $bytes, $as)->assertStatus(201);
        $this->publishPdf($retired, self::TITLE, $bytes, $as)->assertStatus(201);
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentBook::class)->retire($retired, ActedBy::system(), null));

        $this->callOperation('GET', self::pathOf($retired).'/versions/2/pdf')->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        foreach ([[$agreement, []], [$retired, $reader]] as [$document, $headers]) {
            $read = $this->callOperation('GET', self::pathOf($document).'/versions/2/pdf', headers: $headers)->assertStatus(200)
                ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")->assertHeader('Cache-Control', StoredFileDownload::CACHE_CONTROL);
            $this->assertStringStartsWith('attachment;', (string) $read->headers->get('Content-Disposition'));
            $this->assertStringContainsString(self::TITLE.'.pdf', (string) $read->headers->get('Content-Disposition'), 'Saved under the version\'s title.');
            $this->assertSame(hash('sha256', $bytes), hash('sha256', (string) $read->streamedContent()), 'The bytes read back have the digest of those published.');
        }
        $this->callOperation('GET', self::pathOf($agreement).'/versions/1/pdf')->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', self::pathOf($agreement).'/versions/9/pdf')->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_pdf_of_a_document_no_longer_an_agreement_is_read_by_whoever_reads_the_document(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentEdit]);
        [, $member] = $this->signedIn([]);
        [, $reader] = $this->signedIn([Permission::MessagesDocumentView]);
        $agreement = $this->documents->agreement();
        $bytes = $this->pdfBytes(1100);
        $this->publishPdf($agreement, self::TITLE, $bytes, $as)->assertStatus(201);
        $this->publish(self::pathOf($agreement), ['title' => self::TITLE, 'body' => "Now text.\n"], $as)->assertStatus(201);
        $this->callOperation('DELETE', self::pathOf($agreement).'/signing', headers: $this->withTagOf(self::pathOf($agreement), $as))->assertStatus(200);

        $this->callOperation('GET', self::pathOf($agreement).'/versions/2/pdf')->assertStatus(200);
        $this->callOperation('PATCH', self::pathOf($agreement), ['audience' => ['set' => 'goodStanding']], $this->withTagOf(self::pathOf($agreement), $as))->assertStatus(200);
        $this->callOperation('GET', self::pathOf($agreement).'/versions/2/pdf', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $read = $this->callOperation('GET', self::pathOf($agreement).'/versions/2/pdf', headers: $reader)->assertStatus(200);
        $this->assertSame(hash('sha256', $bytes), hash('sha256', (string) $read->streamedContent()), 'A caller who reads every document reads it.');
    }

    public function test_signing_is_not_cleared_while_the_agreement_stands_at_a_pdf_and_is_once_a_text_follows(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->documents->agreement();
        $this->publishPdf($agreement, self::TITLE, $this->pdfBytes(500), $as)->assertStatus(201);

        $this->callOperation('DELETE', self::pathOf($agreement).'/signing', headers: $this->withTagOf(self::pathOf($agreement), $as))->assertStatus(409)
            ->assertJsonPath('error.code', 'documentIsPdf')->assertJsonPath('error.message', 'Publish the agreement as text first, then stop requiring signing.');
        $this->assertTrue($this->stored(Document::class)->whereKey($agreement->id)->sole()->signing, 'It is still an agreement.');
        $this->publish(self::pathOf($agreement), ['title' => self::TITLE, 'body' => "Text again.\n"], $as)->assertStatus(201);
        $this->callOperation('DELETE', self::pathOf($agreement).'/signing', headers: $this->withTagOf(self::pathOf($agreement), $as))->assertStatus(200)->assertJsonPath('signing', null);
    }

    /**
     * Bytes of a PDF of exactly a size: the header a PDF begins with, then printable filler of the test's own.
     *
     * @param  int  $size  How many bytes.
     */
    private function pdfBytes(int $size): string
    {
        $head = "%PDF-1.7\n";
        $filler = bin2hex(random_bytes(max(1, min(4096, intdiv($size, 2) + 1))));

        return $head.substr(str_repeat($filler, intdiv($size, strlen($filler)) + 1), 0, $size - strlen($head));
    }

    /**
     * Publish a version given as a PDF through the operation.
     *
     * @param  Document  $document  The document.
     * @param  string  $title  The title.
     * @param  string  $bytes  The PDF's bytes, sent in base64.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function publishPdf(Document $document, string $title, string $bytes, array $headers): TestResponse
    {
        return $this->publish(self::pathOf($document), ['title' => $title, 'pdfBase64' => base64_encode($bytes)], $headers);
    }

    /**
     * The words of a `malformed` refusal beside one field.
     *
     * @param  TestResponse<Response>  $refused  The answer.
     * @param  string  $field  The field.
     */
    private function refusedField(TestResponse $refused, string $field): mixed
    {
        $refused->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        return $refused->json('error.fields.'.$field);
    }

    /**
     * What a publish of a document leaves: its versions, every stored file of the purpose, an orphan included, every
     * audit entry of a version or a stored file, its announcements, and every object the test's storage plugin holds.
     * Each run of the class has its database to itself while a test runs, so a count of every row is the test's own.
     *
     * @param  Document  $document  The document.
     * @return array{versions: int, files: int, entries: int, announced: int, objects: int}
     */
    private function leftBy(Document $document): array
    {
        return [
            'versions' => $this->stored(DocumentVersion::class)->where('document_id', $document->id)->count(),
            'files' => $this->stored(StoredFile::class)->where('purpose', DocumentVersionPdfs::PURPOSE)->count(),
            'entries' => DB::table('audit_entries')->whereIn('record_type', ['documentVersion', 'storedFile'])->count(),
            'announced' => DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("ids->>'documentId' = ?", [$document->public_id])->count(),
            'objects' => $this->objectsKept(),
        ];
    }

    /**
     * How many objects the test's storage plugin holds in its folder.
     */
    private function objectsKept(): int
    {
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->storageFolder, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile()) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * How many statements a call reads.
     *
     * @param  \Closure(): TestResponse<Response>  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use (&$count): void {
            $count++;
        });
        $call();

        return $count;
    }
}
