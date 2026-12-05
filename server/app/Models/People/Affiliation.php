<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\People\Affiliations;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An affiliation for a lower price (docs/design.md MEM-23): that the organization confirmed a person holds an affiliation of a type, such as
 * student, until the day it runs out, who recorded it and when, and, where it was ended early, who
 * ended it, when and why. Nothing of the document is kept. An affiliation holds on a day while it is not ended
 * and the day is on or before the day it runs out, worked out at each read ({@see Affiliations::heldOn()}),
 * never stored. It changes only by its end and a merge. Written only through {@see Affiliations}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Who holds it.
 * @property int $affiliation_type_id Its type.
 * @property string $runs_out_on The last day it holds, `Y-m-d`.
 * @property ?int $recorded_by_person_id Who recorded it; null where an integration key did.
 * @property ?int $recorded_by_integration_key_id The integration key that recorded it; null where an admin did.
 * @property CarbonImmutable $recorded_at When it was recorded.
 * @property ?CarbonImmutable $ended_at When it was ended early; null while it is not.
 * @property ?int $ended_by_person_id Who ended it; null where it is not ended or a key ended it.
 * @property ?int $ended_by_integration_key_id The integration key that ended it; null where none did.
 * @property ?string $end_reason Why it was ended; null while it is not.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('affiliations')]
#[Fillable(['person_id', 'affiliation_type_id', 'runs_out_on', 'recorded_by_person_id', 'recorded_by_integration_key_id', 'recorded_at', 'ended_at', 'ended_by_person_id', 'ended_by_integration_key_id', 'end_reason'])]
final class Affiliation extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, since nothing of the document is kept.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'affiliation_type_id' => AuditClass::Ordinary,
            'runs_out_on' => AuditClass::Ordinary,
            'recorded_by_person_id' => AuditClass::Ordinary,
            'recorded_by_integration_key_id' => AuditClass::Ordinary,
            'recorded_at' => AuditClass::Ordinary,
            'ended_at' => AuditClass::Ordinary,
            'ended_by_person_id' => AuditClass::Ordinary,
            'ended_by_integration_key_id' => AuditClass::Ordinary,
            'end_reason' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the person who holds it, its type, and who recorded and ended it.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'person_id' => AuditReference::toRecord(Person::class),
            'affiliation_type_id' => AuditReference::toRecord(AffiliationType::class),
            'recorded_by_person_id' => AuditReference::toRecord(Person::class),
            'recorded_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'ended_by_person_id' => AuditReference::toRecord(Person::class),
            'ended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    public static function personColumns(): array
    {
        return ['person_id', 'recorded_by_person_id', 'ended_by_person_id'];
    }

    /**
     * The row key of the person it belongs to: who holds it.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'affiliation_type_id' => 'integer',
            'recorded_by_person_id' => 'integer',
            'recorded_by_integration_key_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'ended_by_person_id' => 'integer',
            'ended_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
