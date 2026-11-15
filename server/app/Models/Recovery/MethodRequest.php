<?php

declare(strict_types=1);

namespace App\Models\Recovery;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Recovery\MethodRequests;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A request that a person save a payment method while nothing is owed (docs/design.md PAY-49, MIG-5,
 * PAY-59, decision 35): who is asked, why, by which admin, where a person asked, and when. Whether they have since saved one is
 * read from their saved methods, never stored. Kept as it was written. Written only through
 * {@see MethodRequests}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Who is asked.
 * @property RecoveryMethodRequestReason $reason Why.
 * @property ?int $requested_by_person_id The admin who asked; null where an integration key asked.
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('method_requests')]
#[Fillable(['person_id', 'reason', 'requested_by_person_id', 'requested_at'])]
final class MethodRequest extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, and who is asked and who asked are references.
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
            'requested_by_person_id' => AuditClass::Ordinary,
            'requested_at' => AuditClass::Ordinary,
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
            'requested_by_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['person_id', 'requested_by_person_id'];
    }

    /**
     * The row key of the person it belongs to: the person asked.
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
            'reason' => RecoveryMethodRequestReason::class,
            'requested_by_person_id' => 'integer',
            'requested_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
