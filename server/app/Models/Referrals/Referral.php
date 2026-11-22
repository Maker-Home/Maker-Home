<?php

declare(strict_types=1);

namespace App\Models\Referrals;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Referrals\ReferralSettlement;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Referrals\JoinReferralService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A referral (docs/design.md REF-1, REF-3, REF-4): a person who joined with a member's referral code,
 * written once, when the join is placed, by {@see JoinReferralService}. A person is referred once at most.
 * It names the membership the join opened, which whether it qualifies is read from, and the code as it was
 * used, which the trail holds as a secret. The day it was made is the day of the referral. Where it stands is
 * worked out at each read and never stored (P6); its settlement is written once, when it is settled.
 *
 * @property int $id
 * @property string $public_id
 * @property int $referrer_person_id The member whose code was used.
 * @property int $referred_person_id The person who joined with it.
 * @property int $membership_id The membership the join opened.
 * @property string $code The code as it was used.
 * @property ?CarbonImmutable $settled_at When it was settled; null until it is.
 * @property ?ReferralSettlement $settlement How it was settled; null until it is.
 * @property CarbonImmutable $created_at When it was made: the day of the referral.
 * @property CarbonImmutable $updated_at
 */
#[Table('referrals')]
#[Fillable(['referrer_person_id', 'referred_person_id', 'membership_id', 'code', 'settled_at', 'settlement'])]
final class Referral extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the code as used is a secret.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'referrer_person_id' => AuditClass::Ordinary,
            'referred_person_id' => AuditClass::Ordinary,
            'membership_id' => AuditClass::Ordinary,
            'code' => AuditClass::Secret,
            'settled_at' => AuditClass::Ordinary,
            'settlement' => AuditClass::Ordinary,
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
            'referrer_person_id' => AuditReference::toRecord(Person::class),
            'referred_person_id' => AuditReference::toRecord(Person::class),
            'membership_id' => AuditReference::toRecord(Membership::class),
        ];
    }

    /**
     * Whether it was settled.
     */
    public function isSettled(): bool
    {
        return $this->settled_at !== null;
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
            'referrer_person_id' => 'integer',
            'referred_person_id' => 'integer',
            'membership_id' => 'integer',
            'settled_at' => 'immutable_datetime',
            'settlement' => ReferralSettlement::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
