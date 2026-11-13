<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\People\HouseholdService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One place of a person in a household, with its first day and its last (docs/design.md MEM-2,
 * MEM-17), so who was in a household on any day is on file. The place a person holds now is the one
 * with no last day, and a person holds at most one such place, which the database holds. Made and
 * closed only through {@see HouseholdService}; a closed place is kept.
 *
 * @property int $id
 * @property string $public_id
 * @property int $household_id
 * @property int $person_id
 * @property string $first_day The first day in the household, `Y-m-d`.
 * @property ?string $last_day The last day in it, `Y-m-d`; null while the person is in it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('household_members')]
#[Fillable(['household_id', 'person_id', 'first_day', 'last_day'])]
final class HouseholdMember extends Model implements AuditedRecord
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
            'household_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'first_day' => AuditClass::Ordinary,
            'last_day' => AuditClass::Ordinary,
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
            'household_id' => AuditReference::toRecord(Household::class),
            'person_id' => AuditReference::toRecord(Person::class),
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
            'household_id' => 'integer',
            'person_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
