<?php

declare(strict_types=1);

namespace App\Models\Programs;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Programs\ProgramCertifications;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One certification a program requires before registering (docs/design.md CERT-5): a person holds a seat
 * in a session of the program only while they hold it, current or due for renewal. A certification is named
 * once on a program, and a program names eight at most. Written only through {@see ProgramCertifications}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $program_id The row key of the program.
 * @property int $certification_id The row key of the certification.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('program_required_certifications')]
#[Fillable(['program_id', 'certification_id'])]
final class ProgramRequiredCertification extends Model implements AuditedRecord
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
            'program_id' => AuditClass::Ordinary,
            'certification_id' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the program, and the certification it requires.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['program_id' => AuditReference::toRecord(Program::class), 'certification_id' => AuditReference::toRecord(Certification::class)];
    }

    /**
     * The trail names the row through its program (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'program_id';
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
            'program_id' => 'integer',
            'certification_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
