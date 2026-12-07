<?php

declare(strict_types=1);

namespace App\Models\Tasks;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Tasks\Tasks;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's or a key's resolution of a task of a task list whose tasks count repeats (docs/design.md
 * QUE-2, P7): who resolved it and when, keyed by the task list, the type of record and the fingerprint the
 * task's occurrences share. It covers every occurrence before it; one after it makes the task again. It
 * is never changed and never removed, and the task list works out from it whether a task is in it (P6).
 * Written only through {@see Tasks}.
 *
 * @property int $id
 * @property string $public_id
 * @property TaskListKey $task_list_key The task list.
 * @property TaskRecordType $record_type What type of record the task's occurrences are.
 * @property string $record_reference The fingerprint they share.
 * @property ?int $resolved_by_person_id The person who resolved it; null where a key did.
 * @property ?int $resolved_by_integration_key_id The integration key that resolved it, where a key called alone; null otherwise.
 * @property CarbonImmutable $resolved_at When.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('task_resolutions')]
#[Fillable(['task_list_key', 'record_type', 'record_reference', 'resolved_by_person_id', 'resolved_by_integration_key_id', 'resolved_at'])]
final class TaskResolution extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, and who resolved it is a reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'task_list_key' => AuditClass::Ordinary,
            'record_type' => AuditClass::Ordinary,
            'record_reference' => AuditClass::Ordinary,
            'resolved_by_person_id' => AuditClass::Ordinary,
            'resolved_by_integration_key_id' => AuditClass::Ordinary,
            'resolved_at' => AuditClass::Ordinary,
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
            'resolved_by_person_id' => AuditReference::toRecord(Person::class),
            'resolved_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['resolved_by_person_id'];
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
            'task_list_key' => TaskListKey::class,
            'record_type' => TaskRecordType::class,
            'resolved_by_person_id' => 'integer',
            'resolved_by_integration_key_id' => 'integer',
            'resolved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
