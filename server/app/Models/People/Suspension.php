<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\People\SuspensionService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A suspension of a person (docs/design.md MEM-10): who, why, from when, until when and by whom. It
 * holds from `starts_at` until `ends_at`, or until it is lifted, which sets `ends_at` to that moment and
 * names who lifted it. Whether a person is suspended is derived from these rows at the moment asked,
 * and the row stays as history. It is separate from payment. Made and lifted only through
 * {@see SuspensionService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person suspended.
 * @property string $reason Why, as the admin wrote it.
 * @property CarbonImmutable $starts_at
 * @property ?CarbonImmutable $ends_at When it ends or ended; null while it holds until lifted.
 * @property int $suspended_by_person_id Who suspended them.
 * @property ?int $lifted_by_person_id Who lifted it; null unless it was lifted.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('suspensions')]
#[Fillable(['person_id', 'reason', 'starts_at', 'ends_at', 'suspended_by_person_id', 'lifted_by_person_id'])]
final class Suspension extends Model implements AuditedRecord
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
            'person_id' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'starts_at' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
            'suspended_by_person_id' => AuditClass::Ordinary,
            'lifted_by_person_id' => AuditClass::Ordinary,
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
            'person_id' => AuditReference::toRecord(Person::class),
            'suspended_by_person_id' => AuditReference::toRecord(Person::class),
            'lifted_by_person_id' => AuditReference::toRecord(Person::class),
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
            'person_id' => 'integer',
            'suspended_by_person_id' => 'integer',
            'lifted_by_person_id' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
