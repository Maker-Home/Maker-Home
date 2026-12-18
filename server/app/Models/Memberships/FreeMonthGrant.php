<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Memberships\FreeMonthService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One act of giving a membership free months (docs/design.md PAY-73): how many, why, in words written for
 * the member, whose invoice shows them, and who gave them, a person or an integration key, or neither where
 * the system gave them for a record elsewhere, which it names once. A free month is not money: this is no
 * row of the ledger. A grant with no month used can be taken back, which keeps the row and marks when and by
 * whom. How many months are used and left is worked out at each read and never stored. Written only through
 * {@see FreeMonthService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_id
 * @property int $months How many months it gives, 1 to 12.
 * @property string $reason Why, written for the member.
 * @property ?int $granted_by_person_id The admin who gave it; null where a key or the system did.
 * @property ?int $granted_by_integration_key_id The integration key that gave it, where a key called alone; null otherwise.
 * @property ?string $source_record The record elsewhere the system gave it for, such as a referral; null for one an admin gave.
 * @property ?CarbonImmutable $taken_back_at When it was taken back; null while it stands.
 * @property ?int $taken_back_by_person_id The admin who took it back; null where a key did, or it stands.
 * @property ?int $taken_back_by_integration_key_id The integration key that took it back, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at When it was given.
 * @property CarbonImmutable $updated_at
 */
#[Table('free_month_grants')]
#[Fillable(['membership_id', 'months', 'reason', 'granted_by_person_id', 'granted_by_integration_key_id', 'source_record', 'taken_back_at', 'taken_back_by_person_id', 'taken_back_by_integration_key_id'])]
final class FreeMonthGrant extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The reason is written for the member and shown on their invoice, as a
     * line's words are, so it is ordinary; who gave it and took it back are references.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'membership_id' => AuditClass::Ordinary,
            'months' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'granted_by_person_id' => AuditClass::Ordinary,
            'granted_by_integration_key_id' => AuditClass::Ordinary,
            'source_record' => AuditClass::Ordinary,
            'taken_back_at' => AuditClass::Ordinary,
            'taken_back_by_person_id' => AuditClass::Ordinary,
            'taken_back_by_integration_key_id' => AuditClass::Ordinary,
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
            'granted_by_person_id' => AuditReference::toRecord(Person::class),
            'granted_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'taken_back_by_person_id' => AuditReference::toRecord(Person::class),
            'taken_back_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a grant of free months through its membership (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'membership_id';
    }

    /**
     * Whether it was taken back.
     */
    public function isTakenBack(): bool
    {
        return $this->taken_back_at !== null;
    }

    /**
     * The person its membership belongs to now, whose relationship to the caller the permission function
     * reads (docs/design.md PRM-15): as the membership answers it.
     *
     * @throws \LogicException When its membership is not on file, which a grant never leaves.
     */
    #[\Override]
    public function personKey(): int
    {
        $membership = $this->membership;

        return $membership instanceof Membership ? $membership->personKey() : throw new \LogicException('A grant\'s membership is always on file.');
    }

    /**
     * The membership it was given to.
     *
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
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
            'months' => 'integer',
            'granted_by_person_id' => 'integer',
            'granted_by_integration_key_id' => 'integer',
            'taken_back_at' => 'immutable_datetime',
            'taken_back_by_person_id' => 'integer',
            'taken_back_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
