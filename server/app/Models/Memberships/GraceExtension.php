<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Memberships\GraceExtensionService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's extension of the grace of one membership, with a reason, or the clearing of one
 * (docs/design.md PAY-26, MEM-6): until which day grace runs, why, in the admin's words, and who did it, a
 * person or an integration key. A clearing has neither a day nor a reason. Rows are only added and kept as
 * they were written; the newest of a membership made by a day answers for that day, so whether a
 * membership stands in grace is worked out from them at each read and never stored. Written only through
 * {@see GraceExtensionService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $membership_id
 * @property ?string $until The last day of grace, `Y-m-d`; null for a row that clears the extension before it.
 * @property ?string $reason Why, as the admin wrote it; null for a clearing.
 * @property ?int $extended_by_person_id The admin who did it; null where an integration key did.
 * @property ?int $extended_by_integration_key_id The integration key that did it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('grace_extensions')]
#[Fillable(['membership_id', 'until', 'reason', 'extended_by_person_id', 'extended_by_integration_key_id'])]
final class GraceExtension extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The reason is the admin's words about a person's circumstances, so it is
     * sensitive (AUD-9), as a suspension's reason is; the rest is ordinary, and who did it is a reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'membership_id' => AuditClass::Ordinary,
            'until' => AuditClass::Ordinary,
            'reason' => AuditClass::Sensitive,
            'extended_by_person_id' => AuditClass::Ordinary,
            'extended_by_integration_key_id' => AuditClass::Ordinary,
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
            'extended_by_person_id' => AuditReference::toRecord(Person::class),
            'extended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names an extension of grace through its membership (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'membership_id';
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['extended_by_person_id'];
    }

    /**
     * Whether it extends grace, rather than clearing an extension.
     */
    public function isExtension(): bool
    {
        return $this->until !== null;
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
            'extended_by_person_id' => 'integer',
            'extended_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
