<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Memberships\MembershipService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A pause of a membership (docs/design.md MEM-8): from the day it starts until the day the membership
 * resumes, which is the first day not paused, why, and who asked. With no day to resume on it holds
 * until it is resumed on request, which sets that day. A pause that resumes on the day it starts paused
 * nothing and stays as history. The reason may be personal, so it is sensitive (AUD-9). Made and
 * changed only through {@see MembershipService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_id
 * @property string $starts_on `Y-m-d`
 * @property ?string $resumes_on The first day not paused, `Y-m-d`; null until it is set.
 * @property string $reason
 * @property ?int $paused_by_person_id Who asked; null for a pause the import brought.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('membership_pauses')]
#[Fillable(['membership_id', 'starts_on', 'resumes_on', 'reason', 'paused_by_person_id'])]
final class MembershipPause extends Model implements AuditedRecord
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
            'membership_id' => AuditClass::Ordinary,
            'starts_on' => AuditClass::Ordinary,
            'resumes_on' => AuditClass::Ordinary,
            'reason' => AuditClass::Sensitive,
            'paused_by_person_id' => AuditClass::Ordinary,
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
            'membership_id' => AuditReference::toRecord(Membership::class),
            'paused_by_person_id' => AuditReference::toRecord(Person::class),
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
            'membership_id' => 'integer',
            'paused_by_person_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
