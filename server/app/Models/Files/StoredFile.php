<?php

declare(strict_types=1);

namespace App\Models\Files;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Files\StoredFileType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\ProviderRecord;
use App\Models\People\WritesMoments;
use App\Services\Files\StoredFiles;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One file the system keeps (docs/design.md SEC-17, CNT-3, decision 51 of the plan): what it is for, the
 * record it belongs to, its type as its bytes decided it, its size and fingerprint, and where it is kept,
 * at which storage provider and in that provider's terms. A file kept encrypted carries its own key,
 * itself encrypted under the keyring, so a replaced master key encrypts again only that key (SEC-64), and
 * no fingerprint of its plain bytes: the sealed stream proves them, and a fingerprint kept in clear here
 * and in the audit trail would let anyone who reads either confirm a guessed document (SEC-4, AUD-9).
 *
 * The record it belongs to is named by its purpose, which says the kind of record, and the row of that
 * record; nothing reaches a file but through that record. A row is made when a file is kept, its owner
 * moves only when two people are merged, and it is removed when the file is; nothing else about it ever
 * changes. Written and read only through {@see StoredFiles}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $purpose The name of what it is kept for.
 * @property int $owner_id The row of the record it belongs to, of the kind its purpose names.
 * @property StoredFileType $file_type Its type.
 * @property int $size_bytes Its own size.
 * @property ?string $sha256 The SHA-256 of its own bytes, in hex; null for a file kept encrypted.
 * @property int $provider_id The storage provider that keeps it.
 * @property string $location Where that provider keeps it.
 * @property int $kept_size_bytes The size of what the provider keeps.
 * @property string $kept_sha256 The SHA-256 of what the provider keeps, in hex.
 * @property ?string $encrypted_key Its own key under the keyring; null for a file kept as it is.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('stored_files')]
#[Fillable(['purpose', 'owner_id', 'file_type', 'size_bytes', 'sha256', 'provider_id', 'location', 'kept_size_bytes', 'kept_sha256', 'encrypted_key'])]
final class StoredFile extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The file's key is a secret; nothing else here says anything of the
     * content of a file kept encrypted, whose plain fingerprint is not kept.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'purpose' => AuditClass::Ordinary,
            'owner_id' => AuditClass::Ordinary,
            'file_type' => AuditClass::Ordinary,
            'size_bytes' => AuditClass::Ordinary,
            'sha256' => AuditClass::Ordinary,
            'provider_id' => AuditClass::Ordinary,
            'location' => AuditClass::Ordinary,
            'kept_size_bytes' => AuditClass::Ordinary,
            'kept_sha256' => AuditClass::Ordinary,
            'encrypted_key' => AuditClass::Secret,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to. The owner is a record of the kind the purpose names, so no
     * one model is named for it, and the entry says only that it changed.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'owner_id' => AuditReference::withheld(),
            'provider_id' => AuditReference::toRecord(ProviderRecord::class),
        ];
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
            'owner_id' => 'integer',
            'file_type' => StoredFileType::class,
            'size_bytes' => 'integer',
            'provider_id' => 'integer',
            'kept_size_bytes' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
