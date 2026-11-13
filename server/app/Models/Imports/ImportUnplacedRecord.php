<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Imports\ImportRuns;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A record a run could not place (docs/design.md MIG-3): its kind at the source, the source's own
 * reference for it and why, so a person settles it and nothing is guessed. Written only through
 * {@see ImportRuns}, as the run ends.
 *
 * @property int $id
 * @property string $public_id
 * @property int $import_run_id
 * @property string $kind The kind of record at the source.
 * @property string $source_reference The source's own reference for it.
 * @property string $reason Why it could not be placed, for an admin.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('import_unplaced_records')]
#[Fillable(['import_run_id', 'kind', 'source_reference', 'reason'])]
final class ImportUnplacedRecord extends Model implements AuditedRecord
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
            'import_run_id' => AuditClass::Ordinary,
            'kind' => AuditClass::Ordinary,
            'source_reference' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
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
        return ['import_run_id' => AuditReference::toRecord(ImportRun::class)];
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
            'import_run_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
