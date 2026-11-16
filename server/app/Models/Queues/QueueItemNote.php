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
 * A note a person wrote on a queue item (docs/design.md QUE-2), kept by the queue and the record the
 * item's fact is about, so it is shown again if the same record comes back into the queue. Its text may
 * say something about a person, so the trail keeps it apart as sensitive. Made only through
 * {@see QueueItems}; a note is never changed.
 *
 * @property int $id
 * @property string $public_id
 * @property QueueKey $queue_key The queue.
 * @property QueueRecordType $record_type What type of record the item's fact is about.
 * @property string $record_reference That record's public id.
 * @property int $person_id Who wrote it.
 * @property string $text What they wrote.
 * @property CarbonImmutable $created_at When.
 * @property CarbonImmutable $updated_at
 */
#[Table('queue_item_notes')]
#[Fillable(['queue_key', 'record_type', 'record_reference', 'person_id', 'text'])]
final class QueueItemNote extends Model implements AuditedRecord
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
            'record_type' => AuditClass::Ordinary,
            'record_reference' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'text' => AuditClass::Sensitive,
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
