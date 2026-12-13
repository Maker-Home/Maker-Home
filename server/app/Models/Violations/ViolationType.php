<?php

declare(strict_types=1);

namespace App\Models\Violations;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Violations\ViolationTypes;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A violation type (docs/design.md VIO-1): one entry of the catalogue the organization keeps of the rules a
 * violation can break, with the points a violation of it adds, the days it counts, whether the person is told,
 * and what usually follows. A type is retired and never deleted: a retired one is offered on no form, and the
 * violations of it keep it. Changing a type changes nothing recorded, since a violation keeps its own copy of
 * the points, the days and whether the person is told. Written only through {@see ViolationTypes}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name Unique among the types not retired, in any case.
 * @property ?string $description
 * @property int $points What a counting violation of it adds, 1 to 100.
 * @property int $counts_for_days How many days a violation of it counts, 1 to 3650.
 * @property bool $person_is_told Whether the person is told of a violation of it.
 * @property ?string $usual_consequence What usually follows, which a new violation of it starts with.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is offered.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('violation_types')]
#[Fillable(['name', 'description', 'points', 'counts_for_days', 'person_is_told', 'usual_consequence', 'retired_at'])]
final class ViolationType extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a type is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'points' => AuditClass::Ordinary,
            'counts_for_days' => AuditClass::Ordinary,
            'person_is_told' => AuditClass::Ordinary,
            'usual_consequence' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
            'points' => 'integer',
            'counts_for_days' => 'integer',
            'person_is_told' => 'boolean',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it: its name.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
