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
 * A note a person wrote on a task (QUE-2), kept by the task list and the record the task's fact is about,
 * so it is shown again if the same record comes back into the task list.
 *
 * Its text may say something about a person, so the trail keeps it apart as sensitive. Made only through
 * {@see Tasks}; a note is never changed. A migration that writes through this model runs before the one
 * that gives the table its name, so on a fresh install it asks which name its table has until it finds this
 * one.
 *
 * @property int $id
 * @property string $public_id
 * @property TaskListKey $task_list_key The task list.
 * @property TaskRecordType $record_type What type of record the task's fact is about.
 * @property string $record_reference That record's public id.
 * @property int $person_id Who wrote it.
 * @property string $text What they wrote.
 * @property CarbonImmutable $created_at When.
 * @property CarbonImmutable $updated_at
 */
#[Table('task_notes')]
#[Fillable(['task_list_key', 'record_type', 'record_reference', 'person_id', 'text'])]
final class TaskNote extends Model implements AuditedRecord
{
    /** The name the table has in the migrations before the one that names it. */
    private const string EARLIER_TABLE = 'queue_item_notes';

    /** @var array<string, true> The databases the table has been found under its name in, which each is asked until it is. */
    private static array $renamedIn = [];

    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * The table's name: its own once the migration that names it has run, and until then the earlier one.
     */
    #[\Override]
    public function getTable(): string
    {
        $table = parent::getTable();
        $database = $this->getConnection()->getDatabaseName();
        if (! isset(self::$renamedIn[$database]) && $this->getConnection()->getSchemaBuilder()->hasTable($table)) {
            self::$renamedIn[$database] = true;
        }

        return isset(self::$renamedIn[$database]) ? $table : self::EARLIER_TABLE;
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
            'text' => AuditClass::Sensitive,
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
     * The trail names a note on a task through its person who wrote it (AUD-7).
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
