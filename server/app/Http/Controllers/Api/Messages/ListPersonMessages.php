<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\Messages\ListPersonMessagesRequest;
use App\Http\Resources\Messages\MessageRecord;
use App\Models\People\Person;
use App\Services\Lists\DayRanges;
use App\Services\Notifications\PersonMessagesInclude;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the messages to a person (docs/design.md MSG-8, NTF-8, ADM-2): an admin's page of a person draws them
 * in its Messages card, and a member reads their own. Every one, the newest first, with where it came from,
 * who it is from, its subject, its channel and its delivery state, kept to the sources, channels, states and
 * span of moments asked. A person reads their own; who else may is the permission function's. Its first ten,
 * with no filter, are also an include of the person's read, `messages`, whose cursor this list goes on from.
 * A message's text is given by its read.
 */
final readonly class ListPersonMessages
{
    /**
     * @param  PersonMessagesInclude  $messages  Builds a page, as the include of the person's read does.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private PersonMessagesInclude $messages,
        private DayRanges $ranges,
    ) {}

    /**
     * One page of the person's messages.
     *
     * @param  ListPersonMessagesRequest  $request  The filters and the page.
     * @param  Person  $personId  The person the path named.
     * @return Page<MessageRecord>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPersonMessagesRequest $request, Person $personId): Page|Refusal
    {
        return $this->messages->page($personId, $request->filter($this->ranges), $request->page(), Caller::of($request));
    }
}
