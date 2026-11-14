<?php

declare(strict_types=1);

namespace App\Models\Reports;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Reports\SavedViews;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved view (docs/design.md REP-3): one person's named set of a report's own parameters, with the
 * column its rows are grouped by. It holds no day: a run of it is for the day or period asked then. It
 * belongs to the person who saved it, who alone reaches it (`reports.savedView.own`). Written only
 * through {@see SavedViews}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose it is.
 * @property string $report_key The report it is a view of.
 * @property string $name Unique among the person's views of the report.
 * @property ?string $group_by The key of the column its rows are grouped by; null for none.
 * @property array<string, string> $parameters The report's own parameters, by name.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('saved_views')]
#[Fillable(['person_id', 'report_key', 'name', 'group_by', 'parameters'])]
final class SavedView extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: a view names a report and the values it narrows to, nothing of a person.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'report_key' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'group_by' => AuditClass::Ordinary,
            'parameters' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the person whose view it is.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The row key of the person it belongs to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'parameters' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
