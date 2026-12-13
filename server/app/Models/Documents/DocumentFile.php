<?php

declare(strict_types=1);

namespace App\Models\Documents;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\AgreementManagedRecord;
use App\Contracts\Permissions\CertificationStewardedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Files\StoredFile;
use App\Models\People\WritesMoments;
use App\Services\Documents\DocumentFiles;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A file attached to a document (docs/design.md CNT-1, CNT-3): the name an admin put it at, unique on its document,
 * and the stored file it stands for, which the files part keeps for the document. Its id is what a document's body
 * names it by, and is kept when a file is put again at the same name. It is reached only through its
 * document, by someone who may see the document. Written only through {@see DocumentFiles}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $document_id
 * @property string $name The name it was put at.
 * @property int $stored_file_id The stored file, kept for the document.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at When it was last put.
 */
#[Table('document_files')]
#[Fillable(['document_id', 'name', 'stored_file_id'])]
final class DocumentFile extends Model implements AgreementManagedRecord, AuditedRecord, CertificationStewardedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** Whether the document a path names it on must be signed, as the path's resolver found it. */
    private bool $onAgreement = false;

    /** The document a path names it on, which says whose stewards write it; null for a file not named by a path. */
    private ?Document $namedOnDocument = null;

    /**
     * Say whether the document a path names this file on must be signed, as the path is resolved, so that whoever
     * writes the document writes its file.
     *
     * @param  bool  $onAgreement  Whether it must be signed.
     * @param  ?Document  $document  The document, which says whose stewards write it and so its file.
     */
    public function namedOn(bool $onAgreement, ?Document $document = null): static
    {
        $this->onAgreement = $onAgreement;
        $this->namedOnDocument = $document;

        return $this;
    }

    /**
     * Whether the document a path names it on must be signed; false for a file not named by a path.
     */
    #[\Override]
    public function mustBeSigned(): bool
    {
        return $this->onAgreement;
    }

    /**
     * The certifications whose stewards write the document a path names it on; none for a file not named by a path.
     *
     * @return list<object>
     */
    #[\Override]
    public function stewardCertifications(): array
    {
        return $this->namedOnDocument?->stewardCertifications() ?? [];
    }

    /**
     * Each column's audit class: nothing of a document's file is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'document_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'stored_file_id' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'document_id' => AuditReference::toRecord(Document::class),
            'stored_file_id' => AuditReference::toRecord(StoredFile::class),
        ];
    }

    /**
     * The name names the file in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['name'];
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'stored_file_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it: the name it was put at.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
