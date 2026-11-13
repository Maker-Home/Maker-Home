<?php

declare(strict_types=1);

namespace App\Models\Queues;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\PostingMode;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Queues\QueueSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What a person set on one queue (docs/design.md QUE-3, QUE-4, D155): whether it posts to an admin
 * channel, and what. The roles it is given to are {@see QueueRole} rows and the channels
 * {@see QueueSharedPlace} rows. Made and changed only through {@see QueueSettings}.
 *
 * @property int $id
 * @property string $public_id
 * @property QueueKey $queue_key The queue.
 * @property PostingMode $posting_mode What it posts.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('queues')]
#[Fillable(['queue_key', 'posting_mode'])]
final class Queue extends Model implements AuditedRecord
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
            'queue_key' => QueueKey::class,
            'posting_mode' => PostingMode::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
