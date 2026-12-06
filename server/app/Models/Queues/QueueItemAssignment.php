<?php

declare(strict_types=1);

namespace App\Models\Queues;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\QueueRecordType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Queues\QueueItems;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Who a queue item is assigned to, so that two people do not work the same one (docs/design.md QUE-2).
 * One row an item at most. It counts only while its item is in the queue and was assigned since the
 * item's fact began, and while its assignee can work the queue, so an assignment falls away by itself
 * when the item leaves; a later assignment of the same item replaces a row that no longer counts. Made,
 * replaced and removed only through {@see QueueItems}. Two migrations written before the table had this name
 * write through this model on a fresh install, so it asks which name its table has until it finds this one
 * ({@see getTable()}).
 *
 * @property int $id
 * @property string $public_id
 * @property QueueKey $queue_key The queue.
 * @property QueueRecordType $record_type What type of record the item's fact is about.
 * @property string $record_reference That record's public id, or on a queue that counts repeats the fingerprint they share.
 * @property int $person_id Who it is assigned to.
 * @property CarbonImmutable $assigned_at When.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('queue_item_assignments')]
#[Fillable(['queue_key', 'record_type', 'record_reference', 'person_id', 'assigned_at'])]
final class QueueItemAssignment extends Model implements AuditedRecord
{
    /** The name the table had before it was renamed. */
    private const string EARLIER_TABLE = 'queue_item_takes';

    /** @var array<string, true> The databases the table has been found under its name in, which each is asked until it is. */
    private static array $renamedIn = [];

    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * The table's name: its own once the migration that renames it has run, and the earlier one before.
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
            'queue_key' => AuditClass::Ordinary,
            'record_type' => AuditClass::Ordinary,
            'record_reference' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'assigned_at' => AuditClass::Ordinary,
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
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
            'queue_key' => QueueKey::class,
            'record_type' => QueueRecordType::class,
            'person_id' => 'integer',
            'assigned_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
