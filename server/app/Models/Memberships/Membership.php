<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Memberships\MembershipBiller;
use App\Http\Resources\Memberships\Membership as MembershipResource;
use App\Http\Resources\Memberships\MembershipAssignment;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Memberships\MembershipService;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's holding of a plan over time (docs/design.md MEM-6, MEM-11, MIG-14): who holds it, who
 * pays, the household it covers where the plan is a family plan, and who bills it. Its paid spans are
 * {@see MembershipPeriod} rows; its start, its paid-through
 * day and its standing are derived from them when asked and are never stored (P6). A sponsored
 * membership carries its reason and who assigned it, and any membership the reason it was ended
 * early, where an admin ended it. Made and changed only
 * through {@see MembershipService}, which refuses a write of its dates by any writer but the import
 * while the import source bills it (MIG-25). It keeps the day its present biller took charge of it
 * (R66).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Who holds it.
 * @property int $plan_id
 * @property int $payer_person_id Who pays for it.
 * @property ?int $household_id The household it covers; null for a membership of one person.
 * @property MembershipBiller $billed_by
 * @property string $biller_since The day its present biller took charge of it, `Y-m-d`.
 * @property ?string $biller_reason Why its biller last changed: as the admin wrote it, or Switched automatically where the automatic switch changed it; null where none was given.
 * @property ?string $ends_on The last day it runs, `Y-m-d`, where one is set.
 * @property ?CarbonImmutable $canceled_at When it was canceled, where it was and the cancellation stands.
 * @property ?int $canceled_by_person_id Who canceled it: its payer, or an admin acting for them.
 * @property ?int $canceled_by_integration_key_id The integration key that canceled it, where a key called alone; null otherwise.
 * @property ?string $assignment_reason Why an admin sponsored it, as they wrote it; null for one that is paid for.
 * @property ?int $assigned_by_person_id The admin who sponsored it; null for one that is paid for.
 * @property ?int $assigned_by_integration_key_id The integration key that sponsored it, where a key called alone; null otherwise.
 * @property ?string $end_reason Why an admin ended it early, where one did.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('memberships')]
#[Fillable(['person_id', 'plan_id', 'payer_person_id', 'household_id', 'billed_by', 'biller_since', 'biller_reason', 'ends_on', 'canceled_at', 'canceled_by_person_id', 'canceled_by_integration_key_id', 'assignment_reason', 'assigned_by_person_id', 'assigned_by_integration_key_id', 'end_reason'])]
final class Membership extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. An assignment's reason, and the reason it was ended early, may say
     * something personal, such as why a membership was sponsored, so both are sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'plan_id' => AuditClass::Ordinary,
            'payer_person_id' => AuditClass::Ordinary,
            'household_id' => AuditClass::Ordinary,
            'billed_by' => AuditClass::Ordinary,
            'biller_since' => AuditClass::Ordinary,
            'biller_reason' => AuditClass::Ordinary,
            'ends_on' => AuditClass::Ordinary,
            'canceled_at' => AuditClass::Ordinary,
            'canceled_by_person_id' => AuditClass::Ordinary,
            'canceled_by_integration_key_id' => AuditClass::Ordinary,
            'assignment_reason' => AuditClass::Sensitive,
            'assigned_by_person_id' => AuditClass::Ordinary,
            'assigned_by_integration_key_id' => AuditClass::Ordinary,
            'end_reason' => AuditClass::Sensitive,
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
            'plan_id' => AuditReference::toRecord(Plan::class),
            'payer_person_id' => AuditReference::toOwner(Person::class),
            'household_id' => AuditReference::toRecord(Household::class),
            'assigned_by_person_id' => AuditReference::toRecord(Person::class),
            'assigned_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'canceled_by_person_id' => AuditReference::toRecord(Person::class),
            'canceled_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Why a membership was sponsored and why it was ended early are fields of its holder, read in the
     * trail by whoever may see them on the holder today: the admin class, which carries the assignment and
     * both reasons (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            [
                'assignment_reason' => [new PersonField(MembershipResource::class, 'assignment'), new PersonField(MembershipAssignment::class, 'reason')],
                'end_reason' => [new PersonField(MembershipResource::class, 'endReason')],
            ],
            'person_id',
        );
    }

    /**
     * Whether it is a sponsored membership (MEM-11, D309): one an admin assigned without charge, which holds
     * the reason and who assigned it. A membership an admin assigned to be paid holds neither, and is
     * paid for as one joined online is.
     */
    public function isSponsored(): bool
    {
        return $this->assignment_reason !== null;
    }

    /**
     * Whether the import source is in charge of its dates and standing (MIG-25).
     */
    public function isInChargeElsewhere(): bool
    {
        return $this->billed_by === MembershipBiller::ImportSource;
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
            'plan_id' => 'integer',
            'payer_person_id' => 'integer',
            'household_id' => 'integer',
            'billed_by' => MembershipBiller::class,
            'canceled_at' => 'immutable_datetime',
            'assigned_by_person_id' => 'integer',
            'assigned_by_integration_key_id' => 'integer',
            'canceled_by_person_id' => 'integer',
            'canceled_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The household it covers, where it covers one.
     *
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * The person it belongs to now, whose relationship to the caller the permission function reads
     * (docs/design.md PRM-15): its holder for a membership of one person, and for one that covers a
     * household the person who pays for the household now, since a household's membership belongs to
     * the household and not to whoever held it first (R207). So its payer reads it as their own and
     * another adult of the household as the payer's account, and one who has left the household reaches
     * it no more. The holder written on the row is never rewritten.
     */
    #[\Override]
    public function personKey(): int
    {
        if ($this->household_id === null) {
            return $this->person_id;
        }

        $household = $this->household;

        return $household instanceof Household ? $household->payer_person_id : $this->person_id;
    }
}
