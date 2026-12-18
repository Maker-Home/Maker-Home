<?php

declare(strict_types=1);

namespace App\Models\People;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\People\HouseholdService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One place of a person in a household, with its first day and its last (docs/design.md MEM-2,
 * MEM-17), so who was in a household on any day is on file. The place a person holds now is the one
 * with no last day, and a person holds at most one such place, which the database holds. Made and
 * closed only through {@see HouseholdService}; a closed place is kept. A place the payer of a plan gave
 * keeps the age band they added the person as, which is never the person's age (AGE-1), who added them, and
 * when a link to set up the person's own sign-in was first asked for (MEM-2, D271).
 *
 * @property int $id
 * @property string $public_id
 * @property int $household_id
 * @property int $person_id
 * @property string $first_day The first day in the household, `Y-m-d`.
 * @property ?string $last_day The last day in it, `Y-m-d`; null while the person is in it.
 * @property ?int $added_as_age_band The age the band starts at that the payer added them as; null for a place given otherwise.
 * @property ?int $added_by_person_id Who added them to the plan: its payer, or an admin acting for them; null for a place given otherwise.
 * @property ?int $added_by_integration_key_id The integration key that added them to the plan, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $link_asked_at When a link to set up their sign-in was first asked for; null while none was.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('household_members')]
#[Fillable(['household_id', 'person_id', 'first_day', 'last_day', 'added_as_age_band', 'added_by_person_id', 'added_by_integration_key_id', 'link_asked_at'])]
final class HouseholdMember extends Model implements AuditedRecord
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
            'household_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'first_day' => AuditClass::Ordinary,
            'last_day' => AuditClass::Ordinary,
            'added_as_age_band' => AuditClass::Ordinary,
            'added_by_person_id' => AuditClass::Ordinary,
            'added_by_integration_key_id' => AuditClass::Ordinary,
            'link_asked_at' => AuditClass::Ordinary,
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
            'household_id' => AuditReference::toShared(Household::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'added_by_person_id' => AuditReference::toRecord(Person::class),
            'added_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names the row through its person (AUD-7).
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
            'household_id' => 'integer',
            'person_id' => 'integer',
            'added_as_age_band' => 'integer',
            'added_by_person_id' => 'integer',
            'added_by_integration_key_id' => 'integer',
            'link_asked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
