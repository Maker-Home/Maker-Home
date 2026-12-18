<?php

declare(strict_types=1);

namespace App\Models\Documents;

use App\Contracts\AuditedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\Files\StoredFileType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Files\StoredFile;
use App\Models\People\WritesMoments;
use App\Services\Documents\DocumentVersions;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One file a version of a document held when it was made (docs/design.md CNT-4): the document file it was, by its
 * public id, the name it was put at, its type and its size, and the stored file that holds its bytes. The
 * document file may since be replaced or taken off; the stored file stays for as long as a version lists it,
 * which the database holds, so the version is read with its files whole. Like its version it is never changed,
 * and it is removed only with its version, when that version is removed by its own rule (AGR-1,
 * {@see removeWithVersion()}). Written only through {@see DocumentVersions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $document_version_id
 * @property string $document_file The public id of the document file it was.
 * @property string $name The name it was put at.
 * @property StoredFileType $file_type Its type, as its bytes decided it.
 * @property int $size_bytes Its size, in bytes.
 * @property int $stored_file_id The stored file that holds its bytes.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('document_version_files')]
#[Fillable(['document_version_id', 'document_file', 'name', 'file_type', 'size_bytes', 'stored_file_id'])]
final class DocumentVersionFile extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** Whether it is being removed with its version ({@see removeWithVersion()}). */
    private bool $removingWithVersion = false;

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
            'document_version_id' => AuditClass::Ordinary,
            'document_file' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'file_type' => AuditClass::Ordinary,
            'size_bytes' => AuditClass::Ordinary,
            'stored_file_id' => AuditClass::Ordinary,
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
            'document_version_id' => AuditReference::toRecord(DocumentVersion::class),
            'stored_file_id' => AuditReference::toRecord(StoredFile::class),
        ];
    }

    /**
     * The trail names a file of a version through its version (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'document_version_id';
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
     * Refuse an update.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation Always: what a version held is never changed.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        throw new AuditPathViolation('What a version of a document held is never changed (CNT-4).');
    }

    /**
     * Remove it with its version, which is being removed by its own rule (AGR-1), through the audit path.
     *
     * @param  DocumentVersion  $version  Its version, being removed ({@see DocumentVersion::removeUnderRule()}).
     *
     * @throws \LogicException When the version is not its own, or is not being removed.
     */
    public function removeWithVersion(DocumentVersion $version): void
    {
        if ($version->id !== $this->document_version_id || ! $version->isBeingRemovedUnderRule()) {
            throw new \LogicException('What a version of a document held is removed only with that version.');
        }
        $this->removingWithVersion = true;
        try {
            $this->delete();
        } finally {
            $this->removingWithVersion = false;
        }
    }

    /**
     * Refuse a delete, but for a removal with its version ({@see removeWithVersion()}).
     *
     * @throws AuditPathViolation When the delete is anything but a removal with its version.
     */
    #[\Override]
    protected function performDeleteOnModel(): void
    {
        if (! $this->removingWithVersion) {
            throw new AuditPathViolation('What a version of a document held is removed only with that version (CNT-4, AGR-1).');
        }
        $this->auditedConnection()->recordServices()->auditPath->write($this, AuditAction::Deleted, function (): bool {
            parent::performDeleteOnModel();

            return true;
        });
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
            'document_version_id' => 'integer',
            'file_type' => StoredFileType::class,
            'size_bytes' => 'integer',
            'stored_file_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
