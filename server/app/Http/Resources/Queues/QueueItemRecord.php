<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Queues\QueueRecordType;
use App\Support\PublicId;

/**
 * The record a queue item's fact is about, as the API gives it (docs/design.md QUE-2): what type of
 * record, and its id.
 */
final readonly class QueueItemRecord
{
    /**
     * @param  QueueRecordType  $type  What type of record.
     * @param  PublicId  $id  Its id.
     */
    public function __construct(
        public QueueRecordType $type,
        public PublicId $id,
    ) {}
}
