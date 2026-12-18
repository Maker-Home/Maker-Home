<?php

declare(strict_types=1);

namespace App\Models\Tools;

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
 * One certification a tool requires (docs/design.md CERT-2, ACC-2): a person uses the tool only while
 * they hold it, current or due for renewal. A certification is named once on a tool, and a tool names ten
 * at most. Written only through {@see PlaceRequirements}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $tool_id The row key of the tool.
 * @property int $certification_id The row key of the certification.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('tool_certifications')]
#[Fillable(['tool_id', 'certification_id'])]
final class ToolCertification extends Model implements AuditedRecord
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
            'tool_id' => AuditClass::Ordinary,
            'certification_id' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the tool, and the certification it requires.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['tool_id' => AuditReference::toRecord(Tool::class), 'certification_id' => AuditReference::toRecord(Certification::class)];
    }

    /**
     * The trail names a certification a tool asks through its tool (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'tool_id';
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
            'tool_id' => 'integer',
            'certification_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
