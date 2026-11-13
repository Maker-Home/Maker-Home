<?php

declare(strict_types=1);

namespace App\Models\Queues;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\ProviderRecord;
use App\Models\People\WritesMoments;
use App\Services\Queues\QueueSettings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One admin channel a queue posts to (docs/design.md QUE-4, SLK-6, SLK-9): the message transport that
 * reaches it and the transport's own name for it. Only counts and the queue's name are posted there,
 * never anything personal. Made and removed only through {@see QueueSettings}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $queue_id The queue.
 * @property int $provider_id The message transport.
 * @property string $place The transport's own name or id for the place.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('queue_shared_places')]
#[Fillable(['queue_id', 'provider_id', 'place'])]
final class QueueSharedPlace extends Model implements AuditedRecord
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
            'queue_id' => AuditClass::Ordinary,
            'provider_id' => AuditClass::Ordinary,
            'place' => AuditClass::Ordinary,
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
            'queue_id' => AuditReference::toRecord(Queue::class),
            'provider_id' => AuditReference::toRecord(ProviderRecord::class),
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
            'queue_id' => 'integer',
            'provider_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
