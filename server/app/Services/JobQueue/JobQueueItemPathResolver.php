<?php

declare(strict_types=1);

namespace App\Services\JobQueue;

use App\Contracts\PathRecordResolver;
use App\Support\JobQueue\QueueItem;
use App\Support\PublicId;

/**
 * Resolves `jobQueueItemId` in a path (docs/design.md SEC-10): an item of the job queue, waiting, running
 * or failed, by the id the queue gave it.
 */
final readonly class JobQueueItemPathResolver implements PathRecordResolver
{
    /**
     * @param  JobQueueItems  $items  The items.
     */
    public function __construct(private JobQueueItems $items) {}

    /**
     * The item an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?QueueItem
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }

        return $this->items->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
