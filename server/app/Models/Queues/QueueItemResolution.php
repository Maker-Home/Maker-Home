<?php

declare(strict_types=1);

namespace App\Models\Queues;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\QueueRecordType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Queues\QueueItems;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's or a key's resolution of an item of a queue whose items count repeats (docs/design.md
 * QUE-2, P7): who resolved it and when, keyed by the queue, the type of record and the fingerprint the
 * item's occurrences share. It covers every occurrence before it; one after it makes the item again. It
 * is never changed and never removed, and the queue works out from it whether an item is in it (P6).
 * Written only through {@see QueueItems}.
 *
 * @property int $id
 * @property string $public_id
 * @property QueueKey $queue_key The queue.
 * @property QueueRecordType $record_type What type of record the item's occurrences are.
 * @property string $record_reference The fingerprint they share.
 * @property ?int $resolved_by_person_id The person who resolved it; null where a key did.
 * @property ?int $resolved_by_integration_key_id The integration key that resolved it, where a key called alone; null otherwise.
 * @property CarbonImmutable $resolved_at When.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('queue_item_resolutions')]
#[Fillable(['queue_key', 'record_type', 'record_reference', 'resolved_by_person_id', 'resolved_by_integration_key_id', 'resolved_at'])]
final class QueueItemResolution extends Model implements AuditedRecord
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
            'queue_key' => AuditClass::Ordinary,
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
            'queue_key' => QueueKey::class,
            'record_type' => QueueRecordType::class,
            'resolved_by_person_id' => 'integer',
            'resolved_by_integration_key_id' => 'integer',
            'resolved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
