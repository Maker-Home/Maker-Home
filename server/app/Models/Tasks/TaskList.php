<?php

declare(strict_types=1);

namespace App\Models\Tasks;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\PostingMode;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Tasks\TaskListSettings;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What a person set on one task list (docs/design.md QUE-3, QUE-4, D155): whether it posts to an admin
 * channel, and what. The roles it is given to are {@see TaskListRole} rows and the channels
 * {@see TaskListDestination} rows. Made and changed only through {@see TaskListSettings}.
 *
 * @property int $id
 * @property string $public_id
 * @property TaskListKey $task_list_key The task list.
 * @property PostingMode $posting_mode What it posts.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('task_lists')]
#[Fillable(['task_list_key', 'posting_mode'])]
final class TaskList extends Model implements AuditedRecord, Referable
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
            'task_list_key' => AuditClass::Ordinary,
            'posting_mode' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
            'task_list_key' => TaskListKey::class,
            'posting_mode' => PostingMode::class,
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
     * The name a reference gives it: its key.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->task_list_key->value;
    }
}
