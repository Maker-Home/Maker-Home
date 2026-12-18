<?php

declare(strict_types=1);

namespace App\Models\Tasks;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\Tasks\TaskListSettings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One admin channel a task list posts to (docs/design.md QUE-4, SLK-6, SLK-9): the message transport that
 * reaches it and the transport's own name for it. Only counts and the task list's name are posted there,
 * never anything personal. Made and removed only through {@see TaskListSettings}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $task_list_id The task list.
 * @property int $plugin_id The message transport.
 * @property string $destination The transport's own name or id for the destination.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('task_list_destinations')]
#[Fillable(['task_list_id', 'plugin_id', 'destination'])]
final class TaskListDestination extends Model implements AuditedRecord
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
            'plugin_id' => AuditClass::Ordinary,
            'destination' => AuditClass::Ordinary,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
        ];
    }

    /**
     * The trail names a chat channel of a task list through its task list (AUD-7).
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
            'plugin_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
