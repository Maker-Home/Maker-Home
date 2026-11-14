<?php

declare(strict_types=1);

namespace App\Models\Billing;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Billing\BillingDays;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The day an account's billing day is counted from (docs/design.md PAY-33, PAY-29, D78, R186, R245). An
 * account is a household where its membership covers one, and otherwise the person who pays: exactly one
 * of the two is named. A household's day is the household's, so a change of its payer moves nothing
 * here. Rows are only added: the first when the account's first paid membership term here begins, and a
 * new one only when a member comes back after their membership ended, or when a membership the import
 * source billed is handed over here. The account's day is its row counted from the latest day. Written
 * and read only through {@see BillingDays}, which a merge of two people also moves rows by.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $person_id The person whose account it is; null for a household's.
 * @property ?int $household_id The household whose account it is; null for a person's.
 * @property string $counted_from The day the billing day is counted from, `Y-m-d`.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('billing_days')]
#[Fillable(['person_id', 'household_id', 'counted_from'])]
final class AccountBillingDay extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. A billing day is no secret: it is the day the member signed up.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'household_id' => AuditClass::Ordinary,
            'counted_from' => AuditClass::Ordinary,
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
            'household_id' => AuditReference::toRecord(Household::class),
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
            'household_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
