<?php

declare(strict_types=1);

namespace App\Models\Certifications;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\HiddenOutsideLimits;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Certifications\CertificationHoldings;
use App\Support\Audit\AuditReference;
use App\Support\Permissions\HoldingLimit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The single record that one person holds one certification (docs/design.md CERT-6, CERT-9, CERT-13):
 * the grants under it, only ever added to, give its periods, and where it stands is worked out from the
 * last of them, never stored (P6). A person holds at most one that is not revoked of a certification. A
 * revocation is recorded on it with when, by whom and why, and a later grant starts a new holding.
 *
 * It is the person's record, reached by them and an adult of their household (D142), and under the limits
 * its certification is under, so an area's steward reaches the holdings of their area's certifications
 * and no other. Written only through {@see CertificationHoldings}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Who holds it.
 * @property int $certification_id What they hold.
 * @property ?CarbonImmutable $revoked_at When it was revoked; null while it is not.
 * @property ?int $revoked_by_person_id Who revoked it; null while it is not, or where nobody on record did.
 * @property ?int $revoked_by_integration_key_id The integration key that revoked it, where a key called alone; null otherwise.
 * @property ?string $revocation_reason Why, in the words of whoever revoked it, 1 to 500 characters; null while it is not revoked.
 * @property CarbonImmutable $created_at When its first grant was made.
 * @property CarbonImmutable $updated_at
 * @property-read Certification $certification
 * @property-read Person $person
 */
#[Table('certification_holdings')]
#[Fillable(['person_id', 'certification_id', 'revoked_at', 'revoked_by_person_id', 'revoked_by_integration_key_id', 'revocation_reason'])]
final class CertificationHolding extends Model implements AuditedRecord, HiddenOutsideLimits, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a holding is secret, and its reason is the words of whoever revoked it, which the holder reads too.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'certification_id' => AuditClass::Ordinary,
            'revoked_at' => AuditClass::Ordinary,
            'revoked_by_person_id' => AuditClass::Ordinary,
            'revoked_by_integration_key_id' => AuditClass::Ordinary,
            'revocation_reason' => AuditClass::Ordinary,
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
            'certification_id' => AuditReference::toRecord(Certification::class),
            'revoked_by_person_id' => AuditReference::toRecord(Person::class),
            'revoked_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The certification held.
     *
     * @return BelongsTo<Certification, $this>
     */
    public function certification(): BelongsTo
    {
        return $this->belongsTo(Certification::class);
    }

    /**
     * Who holds it.
     *
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * The row key of the person who holds it.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * Whether it is under the limits: those its certification is under.
     *
     * @param  list<HoldingLimit>  $limits  The limits the caller's holdings carry.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        return $this->certification->isUnderLimits($limits);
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
            'certification_id' => 'integer',
            'revoked_by_person_id' => 'integer',
            'revoked_by_integration_key_id' => 'integer',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
