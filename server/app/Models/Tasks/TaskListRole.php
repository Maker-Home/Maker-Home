<?php

declare(strict_types=1);

namespace App\Models\Tasks;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Permissions\Role;
use App\Services\Tasks\TaskListSettings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One role a task list is given to (docs/design.md QUE-3, D155): a person who holds the role sees the task list
 * and works its tasks. It is data on the task list; the role itself says nothing about task lists. Made and
 * removed only through {@see TaskListSettings}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $task_list_id The task list.
 * @property int $role_id The role.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('task_list_roles')]
#[Fillable(['task_list_id', 'role_id'])]
final class TaskListRole extends Model implements AuditedRecord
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
            'task_list_id' => AuditClass::Ordinary,
            'role_id' => AuditClass::Ordinary,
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
            'task_list_id' => AuditReference::toRecord(TaskList::class),
            'role_id' => AuditReference::toRecord(Role::class),
        ];
    }

    /**
     * The trail names a role that sees a task list through its task list (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'task_list_id';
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
            'task_list_id' => 'integer',
            'role_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
