<?php

declare(strict_types=1);

namespace App\Models\Scheduling;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Scheduling\Schedule;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A job a person scheduled, or the system scheduled for itself (docs/design.md OPS-12, AUD-4): a
 * schedulable job's key, its arguments, its schedule, and who scheduled it. Made, listed and removed only
 * through {@see ScheduledJobs}; each tick adds every row to Laravel's schedule.
 *
 * @property int $id
 * @property string $public_id
 * @property string $job The key of a schedulable job.
 * @property Schedule $schedule One of the eight schedule names.
 * @property ?CarbonImmutable $run_at When a one-off job runs; null for the others.
 * @property array<string, string|int|float|bool> $parameters The arguments, by parameter name.
 * @property ?string $scheduled_by_person The public id of the person who scheduled it; null for the system and an integration key.
 * @property ?int $scheduled_by_integration_key_id The integration key that scheduled it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('scheduled_jobs')]
#[Fillable(['job', 'schedule', 'run_at', 'parameters', 'scheduled_by_person', 'scheduled_by_integration_key_id'])]
final class ScheduledJob extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /**
     * How a moment is given to the database: with its microseconds and its offset, so the session's own
     * time zone cannot shift it and the columns' precision is kept.
     */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The format the model writes its moments in.
     */
    #[\Override]
    public function getDateFormat(): string
    {
        return self::MOMENT_FORMAT;
    }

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
            'job' => AuditClass::Ordinary,
            'schedule' => AuditClass::Ordinary,
            'run_at' => AuditClass::Ordinary,
            'parameters' => AuditClass::Ordinary,
            'scheduled_by_person' => AuditClass::Ordinary,
            'scheduled_by_integration_key_id' => AuditClass::Ordinary,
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
            'scheduled_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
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
            'schedule' => Schedule::class,
            'run_at' => 'immutable_datetime',
            'parameters' => 'array',
            'scheduled_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
