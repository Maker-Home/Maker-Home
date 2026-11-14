<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Requests\Queues\AddQueueItemNoteRequest;
use App\Http\Resources\Queues\QueueItem;
use App\Services\People\CallingPerson;
use App\Services\Queues\NamesShown;
use App\Services\Queues\QueueItems;
use App\Support\Api\Caller;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;

/**
 * Add a note to a queue item (docs/design.md QUE-2): the item answers with every note it has, the new
 * one last.
 */
final readonly class AddQueueItemNote
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  CallingPerson  $callers  Who writes it.
     * @param  NamesShown  $names  Whose names the caller may see.
     */
    public function __construct(
        private QueueItems $items,
        private CallingPerson $callers,
        private NamesShown $names,
    ) {}

    /**
     * Add it.
     *
     * @param  AddQueueItemNoteRequest  $request  The note.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @param  QueueItemInPath  $queueItemId  The item the path named, in the queue now.
     */
    public function __invoke(AddQueueItemNoteRequest $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): QueueItem
    {
        $state = $this->items->addNote($queueItemId, $this->callers->of($request), $request->text());

        return QueueItem::of($queueKey->declaration->key, $state, $this->names->for(Caller::of($request)), $this->names->factsFor(Caller::of($request)));
    }
}
