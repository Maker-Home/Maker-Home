<?php

declare(strict_types=1);

namespace App\Models\Areas;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Access\PlaceRequirements;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One certification attached to an area (docs/design.md CERT-2, ACC-2), such as one for a whole shop: a
 * person who holds it, current or due for renewal, may come into the area. Marked required, nobody enters
 * the area, or uses anything inside it, without it, whatever else they hold. A certification is named
 * once on an area, and an area names ten at most. Written only through {@see PlaceRequirements}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $area_id The row key of the area.
 * @property int $certification_id The row key of the certification.
 * @property bool $required Whether the area marks it as required.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('area_certifications')]
#[Fillable(['area_id', 'certification_id', 'required'])]
final class AreaCertification extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of it is secret.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'certification_id' => AuditClass::Ordinary,
            'required' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the area, and the certification attached to it.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['area_id' => AuditReference::toRecord(Area::class), 'certification_id' => AuditReference::toRecord(Certification::class)];
    }

    /**
     * The trail names a certification an area asks through its area (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'area_id';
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
            'area_id' => 'integer',
            'certification_id' => 'integer',
            'required' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
