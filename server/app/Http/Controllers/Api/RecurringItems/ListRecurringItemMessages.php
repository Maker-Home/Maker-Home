<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\Items\RecurringItem;
use App\Services\Items\RecurringItemMessages;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the messages sent to the holder about one holding of an extra item (docs/design.md SVC-14, SVC-15,
 * MSG-8), the newest first: the notices of its take, its expiry and its ending, and each step of the sequence
 * that tells them to clear its unit, each with its channel, when it was sent and its delivery state. Whether a
 * message was read is not known. A unit's page shows the first page beside the unit, and this list goes on
 * from its cursor. Whoever may read the holding reads them.
 */
final readonly class ListRecurringItemMessages
{
    /**
     * @param  RecurringItemMessages  $messages  The messages.
     */
    public function __construct(private RecurringItemMessages $messages) {}

    /**
     * One page of the messages.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  RecurringItem  $recurringItemId  The holding the path named.
     * @return Page<MessageRecord>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, RecurringItem $recurringItemId): Page|Refusal
    {
        return $this->messages->page($recurringItemId, $request->page(), Caller::of($request));
    }
}
