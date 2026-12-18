<?php

declare(strict_types=1);

namespace App\Models\Referrals;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Referrals\ReferralCodes;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A member's referral code (docs/design.md REF-1, SEC-10): one for each person at most, made when they ask
 * for it and never before, random and telling nothing of them. The code is held as a secret by the trail,
 * which says it changed and never holds it. Written only through {@see ReferralCodes}, and moved by a merge.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose code it is.
 * @property string $code Eight characters of Crockford's base32, upper case.
 * @property CarbonImmutable $created_at When it was made.
 * @property CarbonImmutable $updated_at
 */
#[Table('referral_codes')]
#[Fillable(['person_id', 'code'])]
final class ReferralCode extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the code is a secret.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'code' => AuditClass::Secret,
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names a referral code through its person, never by the code (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
