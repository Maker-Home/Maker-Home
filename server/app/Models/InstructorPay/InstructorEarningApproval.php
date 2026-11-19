<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorEarnings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The treasurer's approval of one line of what an instructor earned (docs/design.md INS-5, P7): one for a
 * line at most, and who gave it: a person, or an integration key (API-22). Kept as written; a merge moves who gave it. Written only through
 * {@see InstructorEarnings}. Its public id is for the audit trail alone.
 *
 * @property int $id
 * @property string $public_id
 * @property int $instructor_earning_id
 * @property ?int $approved_by_person_id The person who approved it; null where a key did.
 * @property ?int $approved_by_integration_key_id The integration key that approved it; null where a person did.
 * @property CarbonImmutable $created_at When it was approved.
 * @property CarbonImmutable $updated_at
 */
#[Table('instructor_earning_approvals')]
#[Fillable(['instructor_earning_id', 'approved_by_person_id', 'approved_by_integration_key_id'])]
final class InstructorEarningApproval extends Model implements AuditedRecord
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
        foreach (['public_id', 'instructor_earning_id', 'approved_by_person_id', 'approved_by_integration_key_id', 'created_at', 'updated_at'] as $column) {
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
            'instructor_earning_id' => AuditReference::toRecord(InstructorEarning::class),
            'approved_by_person_id' => AuditReference::toRecord(Person::class),
            'approved_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
        return ['approved_by_person_id'];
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
            'instructor_earning_id' => 'integer',
            'approved_by_person_id' => 'integer',
            'approved_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
