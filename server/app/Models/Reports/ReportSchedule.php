<?php

declare(strict_types=1);

namespace App\Models\Reports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Permissions\Role;
use App\Services\Reports\ReportSchedules;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A report sent on a schedule (docs/design.md REP-5, SLK-10): the report, with the parameters, the
 * group and the order of the saved view it was made with, copied then so that it sends what was confirmed with a
 * reauthentication, how often, and where it goes: to the holders of a role, worked out each time it is sent, or to
 * a destination. It names who made it, and the view it was made from by its public id alone, so a later
 * change or removal of the view changes nothing it sends. It is never changed, only removed. Written
 * only through {@see ReportSchedules}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $report_key
 * @property ?string $saved_view The public id of the view it was made from; null for none.
 * @property array<string, string> $parameters The report's own parameters it is run with.
 * @property ?string $group_by The column its rows are grouped by; null for none.
 * @property ?string $sort The order of its report's list; null for the list's own.
 * @property ?int $made_by_person_id The person who made it; null where an integration key did.
 * @property ?int $made_by_integration_key_id The integration key that made it, where a key called alone; null where a person did.
 * @property ReportScheduleFrequency $frequency
 * @property ?int $role_id The role whose holders it goes to; null for a destination.
 * @property ?string $destination_plugin The public id of the message transport that reaches the destination.
 * @property ?string $destination The transport's own name for the destination; null for a role.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('report_schedules')]
#[Fillable(['report_key', 'saved_view', 'parameters', 'group_by', 'sort', 'made_by_person_id', 'made_by_integration_key_id', 'frequency', 'role_id', 'destination_plugin', 'destination'])]
final class ReportSchedule extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a schedule is a person's field.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'report_key' => AuditClass::Ordinary,
            'saved_view' => AuditClass::Ordinary,
            'parameters' => AuditClass::Ordinary,
            'group_by' => AuditClass::Ordinary,
            'sort' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'made_by_integration_key_id' => AuditClass::Ordinary,
            'frequency' => AuditClass::Ordinary,
            'role_id' => AuditClass::Ordinary,
            'destination_plugin' => AuditClass::Ordinary,
            'destination' => AuditClass::Ordinary,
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
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'made_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'role_id' => AuditReference::toRecord(Role::class),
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
            'parameters' => 'array',
            'made_by_person_id' => 'integer',
            'made_by_integration_key_id' => 'integer',
            'role_id' => 'integer',
            'frequency' => ReportScheduleFrequency::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
