<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorPayments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A payment the treasurer made to an instructor outside the system (docs/design.md INS-6, P6, P7): how it
 * was paid, its reference, the day and a note, and who recorded it, a person or an integration key. The
 * approved lines of earnings it covers are its lines ({@see InstructorPaymentLine}), and its amount is their
 * total, never stored. A payment recorded by mistake is voided by a record of its own
 * ({@see InstructorPaymentVoid}), and is kept. Kept as written; a merge moves a column that names a person.
 * Written only through {@see InstructorPayments}.
 *
 * It belongs to its instructor, so a person reaches their own (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The instructor paid.
 * @property LedgerOutsideMethod $method
 * @property ?string $reference The check's number or the transfer's reference; null for cash given none.
 * @property string $paid_on The day it was paid, `Y-m-d` in the organization's time zone.
 * @property ?string $note
 * @property ?int $recorded_by_person_id The person who recorded it; null where a key did.
 * @property ?int $recorded_by_integration_key_id The integration key that recorded it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at When it was recorded.
 * @property CarbonImmutable $updated_at
 */
#[Table('instructor_payments')]
#[Fillable(['person_id', 'method', 'reference', 'paid_on', 'note', 'recorded_by_person_id', 'recorded_by_integration_key_id'])]
final class InstructorPayment extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'person_id', 'method', 'reference', 'paid_on', 'note', 'recorded_by_person_id', 'recorded_by_integration_key_id', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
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
            'recorded_by_person_id' => AuditReference::toRecord(Person::class),
            'recorded_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
        return ['person_id', 'recorded_by_person_id'];
    }

    /**
     * The row key of the person it belongs to: its instructor.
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
            'method' => LedgerOutsideMethod::class,
            'recorded_by_person_id' => 'integer',
            'recorded_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
