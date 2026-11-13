<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Imports\ImportRunState;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\ProviderRecord;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Imports\ImportRuns;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One run of an import (docs/design.md MIG-3, MIG-29): which source it read, whether it was a dry run,
 * the one person it brought up to date where it was a refresh, who started it, where it is, what it did
 * with the records it read, and when it started and ended. A failed run keeps why. Its comparison is its
 * {@see ImportComparisonRow} rows, and what it could not place its {@see ImportUnplacedRecord} rows.
 * Made and changed only through {@see ImportRuns}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $provider_id The import source's provider record.
 * @property ?int $person_id The one person the run brought up to date; null for a whole run.
 * @property ?string $started_by_person The public id of the person who started it; null on a schedule.
 * @property bool $dry_run
 * @property ImportRunState $state
 * @property int $made_count
 * @property int $changed_count
 * @property int $unchanged_count
 * @property int $unplaced_count
 * @property int $refused_count
 * @property int $possible_duplicate_count People it made who look like someone already on record.
 * @property ?string $failure Why it failed, for an admin; null unless it failed.
 * @property ?CarbonImmutable $started_at
 * @property ?CarbonImmutable $finished_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('import_runs')]
#[Fillable(['provider_id', 'person_id', 'started_by_person', 'dry_run', 'state', 'made_count', 'changed_count', 'unchanged_count', 'unplaced_count', 'refused_count', 'possible_duplicate_count', 'failure', 'started_at', 'finished_at'])]
final class ImportRun extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. Why a run failed is written for an admin and names no person.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'provider_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'started_by_person' => AuditClass::Ordinary,
            'dry_run' => AuditClass::Ordinary,
            'state' => AuditClass::Ordinary,
            'made_count' => AuditClass::Ordinary,
            'changed_count' => AuditClass::Ordinary,
            'unchanged_count' => AuditClass::Ordinary,
            'unplaced_count' => AuditClass::Ordinary,
            'refused_count' => AuditClass::Ordinary,
            'possible_duplicate_count' => AuditClass::Ordinary,
            'failure' => AuditClass::Ordinary,
            'started_at' => AuditClass::Ordinary,
            'finished_at' => AuditClass::Ordinary,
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
            'provider_id' => AuditReference::toRecord(ProviderRecord::class),
            'person_id' => AuditReference::toRecord(Person::class),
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
            'provider_id' => 'integer',
            'person_id' => 'integer',
            'dry_run' => 'boolean',
            'state' => ImportRunState::class,
            'made_count' => 'integer',
            'changed_count' => 'integer',
            'unchanged_count' => 'integer',
            'unplaced_count' => 'integer',
            'refused_count' => 'integer',
            'possible_duplicate_count' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
