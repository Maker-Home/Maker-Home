<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Contracts\Permissions\RoleReachedRecord;
use App\Contracts\Permissions\TellsOfPerson;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\PublicId;

/**
 * One item of a queue as a path names it (docs/design.md QUE-2): the queue and the item's fact as it
 * holds now. An item is reached through the roles its queue is given to, as its queue is, and an item
 * about a person only by a caller who may see all its queue tells of that person (R106), so an item the
 * caller is not given is not found before its input is read.
 */
final readonly class QueueItemInPath implements RoleReachedRecord, TellsOfPerson
{
    /**
     * @param  QueueInPath  $queue  The queue it is in.
     * @param  QueueFact  $fact  Why it is there.
     */
    public function __construct(
        public QueueInPath $queue,
        public QueueFact $fact,
    ) {}

    /**
     * The row keys of the roles its queue is given to.
     *
     * @return list<int>
     */
    #[\Override]
    public function roleKeys(): array
    {
        return $this->queue->roleKeys;
    }

    /**
     * The person the item is about.
     */
    #[\Override]
    public function toldOf(): ?PublicId
    {
        return $this->fact->person?->publicId();
    }

    /**
     * What its queue tells of that person.
     *
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function tells(): array
    {
        return $this->queue->declaration->key->tells();
    }
}
