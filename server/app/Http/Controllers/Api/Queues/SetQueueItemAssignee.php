<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Requests\Queues\SetQueueItemAssigneeRequest;
use App\Http\Resources\Queues\QueueItem;
use App\Models\People\Person;
use App\Services\Permissions\PersonMentions;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueItemsGiven;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use App\Support\Refusal;

/**
 * Assign a queue item (docs/design.md QUE-2), so that two people do not work the same one: a page of the
 * queue sends it when a person presses Assign to me, or picks another person who works the queue. It sets
 * the item's assignee whole, whoever it was assigned to before; sent twice it is the same as once. The item
 * answers as it now stands, with its new tag.
 */
final readonly class SetQueueItemAssignee
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  QueueItemsGiven  $given  Which items, and which facts that lead to where one is worked, the caller is given.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private QueueItems $items,
        private QueueItemsGiven $given,
        private PersonMentions $mentions,
    ) {}

    /**
     * Assign it.
     *
     * @param  SetQueueItemAssigneeRequest  $request  The person.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @param  QueueItemInPath  $queueItemId  The item the path named, in the queue now.
     * @return QueueItem|Refusal A refusal with code `personDoesNotWorkQueue` for a person who holds none of
     *                           the queue's roles, or is suspended, and alike for an id of nobody.
     */
    public function __invoke(SetQueueItemAssigneeRequest $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): QueueItem|Refusal
    {
        $person = InputRecords::of($request)->one('personId', Person::class);
        if (! $person instanceof Person) {
            return QueueItems::personDoesNotWorkQueue();
        }
        $assigned = $this->items->assign($queueItemId, $person);
        if ($assigned instanceof Refusal) {
            return $assigned;
        }

        return QueueItem::of($queueKey->declaration->key, $assigned, $this->mentions->givenTo(Caller::of($request)), $this->given->factsFor(Caller::of($request)));
    }
}
