<?php

declare(strict_types=1);

namespace App\Models\Services;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Services\ServiceWaitlistEntryEnd;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Services\ServiceWaitlists;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An entry on the waitlist of an extra service (docs/design.md SVC-10): one person's at one service, with
 * until when a unit is held for it while an offer stands, how many offers it let run out, and how it ended,
 * by whom, with the holding it opened. Where it stands and its position in line are worked out when asked,
 * never stored. Written only through {@see ServiceWaitlists}.
 *
 * It belongs to its person, whose relationship to a caller the permission function reads (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $service_id
 * @property int $person_id
 * @property ?CarbonImmutable $offer_expires_at Until when a unit is held for it; null for none offered.
 * @property int $offers_missed How many offers it let run out.
 * @property ?CarbonImmutable $ended_at When it ended; null while it stands.
 * @property ?ServiceWaitlistEntryEnd $ended_as How it ended; null while it stands.
 * @property ?int $ended_by_person_id Who ended it; null for none on record.
 * @property ?int $service_holding_id The holding taking the service opened; null for none.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('service_waitlist_entries')]
#[Fillable(['service_id', 'person_id', 'offer_expires_at', 'offers_missed', 'ended_at', 'ended_as', 'ended_by_person_id', 'service_holding_id'])]
final class ServiceWaitlistEntry extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id', 'ended_by_person_id'];

    /**
     * Each column's audit class: every one is ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'service_id', 'person_id', 'offer_expires_at', 'offers_missed', 'ended_at', 'ended_as', 'ended_by_person_id', 'service_holding_id', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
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
            'person_id' => AuditReference::toOwner(Person::class),
            'ended_by_person_id' => AuditReference::toRecord(Person::class),
            'service_holding_id' => AuditReference::toRecord(ServiceHolding::class),
        ];
    }

    /**
     * The person it belongs to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            throw new \LogicException("The column {$column} of a waitlist entry does not name the person merged away.");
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
            'person_id' => 'integer',
            'offer_expires_at' => 'immutable_datetime',
            'offers_missed' => 'integer',
            'ended_at' => 'immutable_datetime',
            'ended_as' => ServiceWaitlistEntryEnd::class,
            'ended_by_person_id' => 'integer',
            'service_holding_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
