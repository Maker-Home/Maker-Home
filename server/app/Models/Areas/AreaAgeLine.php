<?php

declare(strict_types=1);

namespace App\Models\Areas;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Sessions\AgeLine;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Access\PlaceAgeLines;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An area's line for one age band (docs/design.md AGE-4, PRM-13): the band, named by the age it starts at,
 * and whether a person of it may enter the area by themselves, only while their guardian is present, or
 * not at all. The line holds for everything inside the area too, where it is stricter than theirs. An area
 * has at most one for a band, and a band with none reads alone. A change of a line is a change of a
 * record, in the audit trail. Written only through {@see PlaceAgeLines}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $area_id The row key of the area.
 * @property int $from_age The age the band starts at, in whole years.
 * @property AgeLine $line
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('area_age_lines')]
#[Fillable(['area_id', 'from_age', 'line'])]
final class AreaAgeLine extends Model implements AuditedRecord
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
        return [
            'public_id' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'from_age' => AuditClass::Ordinary,
            'line' => AuditClass::Ordinary,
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
        return ['area_id' => AuditReference::toRecord(Area::class)];
    }

    /**
     * The trail names an age rule through its area (AUD-7).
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
            'from_age' => 'integer',
            'line' => AgeLine::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
