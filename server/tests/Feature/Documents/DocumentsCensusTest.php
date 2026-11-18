<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\People\PersonMerger;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Models\Documents\DocumentVersion;
use App\Models\Documents\DocumentVersionFile;
use App\Models\People\Person;
use App\Services\Documents\DocumentFiles;
use App\Services\Files\StoredFiles;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The documents part's records pass the audit census (docs/design.md AUD-9, R51); a version of a document, and
 * what files it held, is kept as it was written (CNT-4), never changed and never removed, but for a merge moving the person who made
 * it, through the audit path (MEM-14); and a document that holds a file is never deleted around its files
 * (decision 51 of the plan).
 */
final class DocumentsCensusTest extends DocumentsTestCase
{
    /** The part's records. */
    private const array MODELS = [Document::class, DocumentVersion::class, DocumentFile::class, DocumentVersionFile::class];

    /** The part's record tables. */
    private const array TABLES = ['documents', 'document_versions', 'document_files', 'document_version_files'];

    public function test_every_documents_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_documents_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_version_is_never_changed_or_removed(): void
    {
        $document = $this->documents->document(null, 'The words as written.');
        $version = $this->stored(DocumentVersion::class)->where('document_id', $document->id)->firstOrFail();

        $version->setAttribute('body', 'Other words.');
        $this->assertThrows(static fn (): bool => DB::transaction(static fn (): bool => $version->save()), AuditPathViolation::class);
        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $version->delete()), AuditPathViolation::class);

        $this->assertSame('The words as written.', $this->stored(DocumentVersion::class)->whereKey($version->id)->value('body'));
    }

    public function test_what_a_version_held_is_never_changed_or_removed(): void
    {
        $document = $this->documents->document();
        $this->documents->file($document, 'kept.png');
        $held = $this->stored(DocumentVersionFile::class)->where('name', 'kept.png')->whereIn('document_version_id', $this->stored(DocumentVersion::class)->where('document_id', $document->id)->select('id'))->firstOrFail();

        $held->setAttribute('name', 'other.png');
        $this->assertThrows(static fn (): bool => DB::transaction(static fn (): bool => $held->save()), AuditPathViolation::class);
        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $held->delete()), AuditPathViolation::class);

        $this->assertSame('kept.png', $this->stored(DocumentVersionFile::class)->whereKey($held->id)->value('name'));
    }

    public function test_a_document_that_holds_a_file_is_not_deleted_around_it(): void
    {
        $document = $this->documents->document();
        $this->documents->file($document);

        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $document->delete()), \LogicException::class);

        $this->assertSame(1, $this->stored(Document::class)->whereKey($document->id)->count());
        $this->assertCount(1, $this->app->make(StoredFiles::class)->of(DocumentFiles::PURPOSE, $document));
    }

    public function test_a_merge_moves_the_person_who_made_a_version_and_nothing_else(): void
    {
        $maker = $this->people->person();
        $kept = $this->people->person();
        $document = $this->documents->document(null, 'Made by hand.', $maker);
        $version = $this->stored(DocumentVersion::class)->where('document_id', $document->id)->firstOrFail();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $maker));

        $stored = $this->stored(DocumentVersion::class)->whereKey($version->id)->firstOrFail();
        $this->assertSame([$kept->id, 'Made by hand.'], [$stored->made_by_person_id, $stored->body]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'documentVersion')->where('record_public_id', $version->public_id)->where('action', 'updated')->count());
    }
}
