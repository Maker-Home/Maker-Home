<?php

declare(strict_types=1);

namespace App\Models\Tasks;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Tasks\Tasks;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Who a task is assigned to, so that two people do not work the same one (QUE-2).
 *
 * One row a task at most. It counts only while its task is in the task list and was assigned since the
 * task's fact began, and while its assignee can work the task list, so an assignment falls away by itself
 * when the task leaves; a later assignment of the same task replaces a row that does not count. Made,
 * replaced and removed only through {@see Tasks}. Two migrations that write through this model run before
 * the one that gives the table its name, so on a fresh install it asks which name its table has until it
 * finds this one.
 *
 * @property int $id
 * @property string $public_id
 * @property TaskListKey $task_list_key The task list.
 * @property TaskRecordType $record_type What type of record the task's fact is about.
 * @property string $record_reference That record's public id, or on a task list that counts repeats the fingerprint they share.
 * @property int $person_id Who it is assigned to.
 * @property CarbonImmutable $assigned_at When.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('task_assignments')]
#[Fillable(['task_list_key', 'record_type', 'record_reference', 'person_id', 'assigned_at'])]
final class TaskAssignment extends Model implements AuditedRecord
{
    /** @var list<string> The names the table has in the migrations before the one that names it, the latest first. */
    private const array EARLIER_TABLES = ['queue_item_assignments', 'queue_item_takes'];

    /** @var array<string, true> The databases the table has been found under its name in, which each is asked until it is. */
    private static array $renamedIn = [];

    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * The table's name: its own once the migration that names it has run, and until then the latest earlier
     * name the database has.
     */
    #[\Override]
    public function getTable(): string
    {
        $table = parent::getTable();
        $database = $this->getConnection()->getDatabaseName();
        if (isset(self::$renamedIn[$database])) {
            return $table;
        }
        $schema = $this->getConnection()->getSchemaBuilder();
        if ($schema->hasTable($table)) {
            self::$renamedIn[$database] = true;

            return $table;
        }
        foreach (self::EARLIER_TABLES as $earlier) {
            if ($schema->hasTable($earlier)) {
                return $earlier;
            }
        }

        return $table;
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
            'task_list_key' => AuditClass::Ordinary,
            'record_type' => AuditClass::Ordinary,
            'record_reference' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'assigned_at' => AuditClass::Ordinary,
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names an assignee of a task through its person assigned (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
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
            'person_id' => 'integer',
            'assigned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
