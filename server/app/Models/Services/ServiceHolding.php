<?php

declare(strict_types=1);

namespace App\Models\Services;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Services\ServiceHoldings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's holding of an extra service (docs/design.md SVC-2, SVC-4, SVC-5, SVC-8, MIG-28; decision 63
 * of the plan): the service and the term it is billed on, the unit it hands out where the service has
 * numbered units, who holds it, who pays for it, who bills it, the day its terms are counted from and the
 * day it began. What was asked of it is kept as facts: when its member asked to end it, when its take was
 * undone because the charge for it failed or was dropped, and the admin who assigned it, with whether it
 * was given without charge and why. Its paid spans are {@see ServiceHoldingPeriod}s; the confirming that
 * its unit was found empty is a {@see UnitRelease}. Where it stands is derived from those, never stored
 * (SVC-4). Written only through {@see ServiceHoldings}.
 *
 * It belongs to its holder, whose relationship to a caller the permission function reads (PRM-15): the
 * holder reads it as their own, the person who pays for them as the payer.
 *
 * @property int $id
 * @property string $public_id
 * @property int $service_id
 * @property int $service_term_id The term it is billed on, which keeps its price even when taken off.
 * @property ?int $service_unit_id The unit it hands out; null for a service with no numbered units.
 * @property int $holder_person_id Who holds it.
 * @property int $payer_person_id Who pays for it: the person who pays for the holder's membership, or the holder.
 * @property MembershipBiller $billed_by Who bills it: here, or the store an import brought it from until it is switched (MIG-28).
 * @property string $counted_from The day its terms are counted from, `Y-m-d`: its account's billing day.
 * @property string $started_on The day it began, `Y-m-d`.
 * @property ?CarbonImmutable $ending_asked_at When ending it was asked for, so it renews no more; null while it runs on.
 * @property ?CarbonImmutable $undone_at When its take was undone because its charge failed or was dropped; null otherwise.
 * @property ?int $assigned_by_person_id The admin who assigned it; null for one a member took or an import brought.
 * @property bool $assigned_without_charge Whether its first term was given without charge.
 * @property ?string $assignment_reason Why it was assigned without charge, in the admin's words; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('service_holdings')]
#[Fillable(['service_id', 'service_term_id', 'service_unit_id', 'holder_person_id', 'payer_person_id', 'billed_by', 'counted_from', 'started_on', 'ending_asked_at', 'undone_at', 'assigned_by_person_id', 'assigned_without_charge', 'assignment_reason'])]
final class ServiceHolding extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['holder_person_id', 'payer_person_id', 'assigned_by_person_id'];

    /**
     * Each column's audit class. The reason for an assignment without charge is the admin's note for the
     * record of money, written for a holding and not about the person.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'service_id' => AuditClass::Ordinary,
            'service_term_id' => AuditClass::Ordinary,
            'service_unit_id' => AuditClass::Ordinary,
            'holder_person_id' => AuditClass::Ordinary,
            'payer_person_id' => AuditClass::Ordinary,
            'billed_by' => AuditClass::Ordinary,
            'counted_from' => AuditClass::Ordinary,
            'started_on' => AuditClass::Ordinary,
            'ending_asked_at' => AuditClass::Ordinary,
            'undone_at' => AuditClass::Ordinary,
            'assigned_by_person_id' => AuditClass::Ordinary,
            'assigned_without_charge' => AuditClass::Ordinary,
            'assignment_reason' => AuditClass::Ordinary,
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
            'service_id' => AuditReference::toRecord(Service::class),
            'service_term_id' => AuditReference::toRecord(ServiceTerm::class),
            'service_unit_id' => AuditReference::toRecord(ServiceUnit::class),
            'holder_person_id' => AuditReference::toOwner(Person::class),
            'payer_person_id' => AuditReference::toRecord(Person::class),
            'assigned_by_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The person it belongs to: its holder.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->holder_person_id;
    }

    /**
     * Whether its take was undone.
     */
    public function isUndone(): bool
    {
        return $this->undone_at !== null;
    }

    /**
     * Move a column that names the person a merge merges away to the person it keeps (MEM-14), through the
     * audit path.
     *
     * @param  string  $column  One of {@see self::PERSON_COLUMNS}.
     * @param  int  $from  The person merged away.
     * @param  int  $to  The person kept.
     *
     * @throws \LogicException When the column names no person, or not the person merged away.
     */
    public function movePerson(string $column, int $from, int $to): void
    {
        if (! in_array($column, self::PERSON_COLUMNS, true) || $this->getAttribute($column) !== $from) {
            throw new \LogicException("The column {$column} of a holding does not name the person merged away.");
        }
        $this->setAttribute($column, $to);
        $this->save();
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
            'service_id' => 'integer',
            'service_term_id' => 'integer',
            'service_unit_id' => 'integer',
            'holder_person_id' => 'integer',
            'payer_person_id' => 'integer',
            'billed_by' => MembershipBiller::class,
            'ending_asked_at' => 'immutable_datetime',
            'undone_at' => 'immutable_datetime',
            'assigned_by_person_id' => 'integer',
            'assigned_without_charge' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
