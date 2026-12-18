<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Services\InstructorPay\PersonPayments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One approved line of earnings a person payment covers (docs/design.md INS-6, P7). A line of
 * earnings is on one payment that stands at most: its first payment line names no line before it, and a
 * line of a later payment, made after the one before was voided, names that line, so its lines are one
 * chain and the database holds each link to one. Kept as written, and names no person. Written only
 * through {@see PersonPayments}. Its public id is for the audit trail alone.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_payment_id
 * @property int $person_earning_id
 * @property ?int $previous_line_id The line of the same line of earnings on the voided payment before; null for its first.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('person_payment_lines')]
#[Fillable(['person_payment_id', 'person_earning_id', 'previous_line_id'])]
final class PersonPaymentLine extends Model implements AuditedRecord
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
        foreach (['public_id', 'person_payment_id', 'person_earning_id', 'previous_line_id'] as $column) {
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
            'person_payment_id' => AuditReference::toRecord(PersonPayment::class),
            'person_earning_id' => AuditReference::toRecord(PersonEarning::class),
            'previous_line_id' => AuditReference::toRecord(self::class),
        ];
    }

    /**
     * The trail names a line of a payment to a person through its payment (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_payment_id';
    }

    /**
     * It names no person.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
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
            'person_payment_id' => 'integer',
            'person_earning_id' => 'integer',
            'previous_line_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
