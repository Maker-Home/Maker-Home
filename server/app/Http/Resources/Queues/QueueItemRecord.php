<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Queues\QueueRecordKind;
use App\Support\PublicId;

/**
 * The record a queue item's fact is about, as the API gives it (docs/design.md QUE-2): what kind of
 * record, and its id.
 */
final readonly class QueueItemRecord
{
    /**
     * @param  QueueRecordKind  $kind  What kind of record.
     * @param  PublicId  $id  Its id.
     */
    public function __construct(
        public QueueRecordKind $kind,
        public PublicId $id,
    ) {}
}
