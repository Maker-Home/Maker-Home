<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\People\Person;
use App\Services\Notifications\PersonMessagesInclude;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the messages to a person (docs/design.md MSG-8, NTF-8): every one, with its channel and delivery
 * state, the newest first. A person reads their own; who else may is the permission function's. Its
 * first ten are also an include of the person's read, `messages`, whose cursor this list goes on from.
 */
final readonly class ListPersonMessages
{
    /**
     * @param  PersonMessagesInclude  $messages  Builds a page, as the include of the person's read does.
     */
    public function __construct(private PersonMessagesInclude $messages) {}

    /**
     * One page of the person's messages.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<MessageRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->messages->page($personId, $request->page(), Caller::of($request));
    }
}
