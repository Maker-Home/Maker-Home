<?php

declare(strict_types=1);

namespace App\Models\Reports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Reports\ExportPath;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Reports\ReportExports;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One time a report's rows left the system (docs/design.md REP-7, AUD-2): the report and the run, the
 * path, the person or the key it was for, to whom it went, how many rows and how many people they held.
 * A schedule's sending names the schedule and its day, and its maker as the person. The file of a
 * download is kept with it a short time (the purpose `reportExport`). It is written once,
 * when the rows leave, and is changed only by a merge moving the person it names. Written only through
 * {@see ReportExports}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $report_key
 * @property string $report_run The run its rows came from.
 * @property ExportPath $path
 * @property ?int $person_id The person it was for; null for a key alone.
 * @property ?int $integration_key_id The key that pulled it; null for a person.
 * @property string $sent_to The address it went to, or the role it was sent to.
 * @property int $row_count
 * @property int $people_count
 * @property ?string $report_schedule The public id of the schedule that sent it; null for any other path.
 * @property ?string $schedule_day The day the schedule sent it for, `Y-m-d`; null for any other path.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('exports')]
#[Fillable(['report_key', 'report_run', 'path', 'person_id', 'integration_key_id', 'sent_to', 'row_count', 'people_count', 'report_schedule', 'schedule_day'])]
final class Export extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: what left, and where, is the record itself.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'report_key' => AuditClass::Ordinary,
            'report_run' => AuditClass::Ordinary,
            'path' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'integration_key_id' => AuditClass::Ordinary,
            'sent_to' => AuditClass::Ordinary,
            'row_count' => AuditClass::Ordinary,
            'people_count' => AuditClass::Ordinary,
            'report_schedule' => AuditClass::Ordinary,
            'schedule_day' => AuditClass::Ordinary,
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
            'integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
            'person_id' => 'integer',
            'integration_key_id' => 'integer',
            'row_count' => 'integer',
            'people_count' => 'integer',
            'path' => ExportPath::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
