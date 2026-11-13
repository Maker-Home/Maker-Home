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
 * One line of a run's comparison with its source (docs/design.md MIG-3, MIG-6): what is counted, the
 * figure at the source and the figure here, in the run's order. Written only through
 * {@see ImportRuns}, as the run ends.
 *
 * @property int $id
 * @property string $public_id
 * @property int $import_run_id
 * @property int $position Its place in the run's comparison, from 0.
 * @property string $measure What is counted.
 * @property int $source_figure
 * @property int $here_figure
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('import_comparison_rows')]
#[Fillable(['import_run_id', 'position', 'measure', 'source_figure', 'here_figure'])]
final class ImportComparisonRow extends Model implements AuditedRecord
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
            'position' => AuditClass::Ordinary,
            'measure' => AuditClass::Ordinary,
            'source_figure' => AuditClass::Ordinary,
            'here_figure' => AuditClass::Ordinary,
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
            'position' => 'integer',
            'source_figure' => 'integer',
            'here_figure' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
