<?php

declare(strict_types=1);

namespace App\Models\Requirements;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Documents\Document;
use App\Models\People\WritesMoments;
use App\Services\Certifications\CertificationRequirements;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One thing a person must have before something is theirs (docs/design.md CERT-15), at its place in its holder's
 * list: an agreement signed, an ID check on record, or a credential. Its holder is a certification, before it is
 * granted, or an area, before it is entered: exactly one of the two. A holder names each agreement once, and asks
 * an ID check and a credential once each. Whether a person meets it is worked out from their records and never
 * kept. A certification's are written only through {@see CertificationRequirements}.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $certification_id The certification that holds it; null for an area's.
 * @property ?int $area_id The area that holds it; null for a certification's.
 * @property int $position Its place in the list, from 1.
 * @property RequirementType $type
 * @property ?int $document_id The agreement, for an agreement; null for any other type.
 * @property ?CredentialAccepts $accepts Which credential meets it, for a credential; null for any other type.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('requirements')]
#[Fillable(['certification_id', 'area_id', 'position', 'type', 'document_id', 'accepts'])]
final class Requirement extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of it is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'certification_id' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'document_id' => AuditClass::Ordinary,
            'accepts' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: its holder, and the agreement it names.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['certification_id' => AuditReference::toRecord(Certification::class), 'area_id' => AuditReference::toRecord(Area::class), 'document_id' => AuditReference::toRecord(Document::class)];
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
            'certification_id' => 'integer',
            'area_id' => 'integer',
            'position' => 'integer',
            'type' => RequirementType::class,
            'document_id' => 'integer',
            'accepts' => CredentialAccepts::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
