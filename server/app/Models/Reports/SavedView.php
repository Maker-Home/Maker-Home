<?php

declare(strict_types=1);

namespace App\Models\Reports;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\Permissions\SharedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Catalogue\Permission;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Reports\SavedViews;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved view (docs/design.md REP-3): one person's named set of a report's own parameters, with the
 * column its rows are grouped by and the order of its list. It holds no day: a run of it is for the day
 * or period asked then. It belongs to the person who saved it, who alone changes it
 * (`reports.savedView.mine.view`). Its maker shares it, to be read and not changed, with everyone who may open
 * its report's list ({@see SharedRecord}), unless they turn that off: whom that is, its report's own
 * permission, is a fact of the catalogue and not of the row, so it is set on a view as it is read
 * ({@see shareWith()}), and a view it is not set on is shared with nobody. Written only through
 * {@see SavedViews}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose it is.
 * @property string $report_key The report it is a view of.
 * @property string $name Unique among the person's views of the report.
 * @property ?string $group_by The key of the column its rows are grouped by; null for none.
 * @property array<string, string> $parameters The report's own parameters, by name.
 * @property ?string $sort The order of its report's list; null for the list's own.
 * @property ?bool $shared Whether its maker shares it; null only while the migration that adds it is pending.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('saved_views')]
#[Fillable(['person_id', 'report_key', 'name', 'group_by', 'parameters', 'sort', 'shared'])]
final class SavedView extends Model implements AuditedRecord, RecordOfPerson, Referable, SharedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The permission of the list of its report, set as it is read; null where it is not set. */
    private ?Permission $listPermission = null;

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
            'sort' => AuditClass::Ordinary,
            'shared' => AuditClass::Ordinary,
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
     * Set whom it may be shared with: those who hold the permission of its report's list.
     *
     * @param  ?Permission  $listPermission  The permission; null where its report is no longer offered.
     */
    public function shareWith(?Permission $listPermission): self
    {
        $this->listPermission = $listPermission;

        return $this;
    }

    /**
     * The permission of its report's list where its maker shares it and that is set; null otherwise.
     */
    #[\Override]
    public function sharedPermission(): ?Permission
    {
        return $this->shared === true ? $this->listPermission : null;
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
            'shared' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it: its name.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
