<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Notifications\MessageRecords;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the messages to a person (docs/design.md MSG-8, NTF-8): every one, with its channel and delivery
 * state, the newest first. A person reads their own; who else may is the permission function's.
 */
final readonly class ListPersonMessages
{
    /**
     * @param  MessageRecords  $records  The messages.
     */
    public function __construct(private MessageRecords $records) {}

    /**
     * One page of the person's messages.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<MessageRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $page = $this->records->pageFor($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $owner = $personId->publicId();

        return new Page(array_map(static fn (Message $message): MessageRecord => MessageRecord::of($message, $owner), $page->items), $page->nextCursor);
    }
}
