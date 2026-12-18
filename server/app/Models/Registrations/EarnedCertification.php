<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Registrations\Completions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A certification a registration's person earned by completing its class (docs/design.md EVT-10, CERT-3):
 * one of those its program grants, kept with the mark of completion and granted when attendance is
 * submitted. Written only through {@see Completions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $registration_id
 * @property int $certification_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('registration_certifications')]
#[Fillable(['registration_id', 'certification_id'])]
final class EarnedCertification extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'registration_id', 'certification_id'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to: the registration, and the certification.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'registration_id' => AuditReference::toRecord(Registration::class),
            'certification_id' => AuditReference::toRecord(Certification::class),
        ];
    }

    /**
     * The trail names a certification earned through its registration (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'registration_id';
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
            'registration_id' => 'integer',
            'certification_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
