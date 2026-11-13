<?php

declare(strict_types=1);

namespace App\Models\Queues;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\QueueRecordKind;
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
 * Who took a queue item, so that two people do not work the same one (docs/design.md QUE-2). One row an
 * item at most. It counts only while its item is in the queue and was taken since the item's fact
 * began, so a take falls away by itself when the item leaves; a later take of the same record replaces
 * a row that no longer counts. Made, replaced and removed only through {@see QueueItems}.
 *
 * @property int $id
 * @property string $public_id
 * @property QueueKey $queue_key The queue.
 * @property QueueRecordKind $record_kind What kind of record the item's fact is about.
 * @property string $record_reference That record's public id.
 * @property int $person_id Who took it.
 * @property CarbonImmutable $taken_at When.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('queue_item_takes')]
#[Fillable(['queue_key', 'record_kind', 'record_reference', 'person_id', 'taken_at'])]
final class QueueItemTake extends Model implements AuditedRecord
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
            'queue_key' => AuditClass::Ordinary,
            'record_kind' => AuditClass::Ordinary,
            'record_reference' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'taken_at' => AuditClass::Ordinary,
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
            'record_kind' => QueueRecordKind::class,
            'person_id' => 'integer',
            'taken_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
