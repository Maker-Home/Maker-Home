<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\People\PersonRepository;
use App\Http\Requests\Messages\ListMessagesRequest;
use App\Http\Resources\Messages\MessageRecord;
use App\Services\Lists\DayRanges;
use App\Services\Notifications\MessageQuery;
use App\Services\Notifications\MessageResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List every message sent to a person (docs/design.md MSG-8, ADM-1): the admin's page Messages, under
 * Communications, draws it. Every message to anyone, the newest first, with whom it went to, where it came
 * from (the system, an instructor, a student, an admin or a broadcast), who it is from, its subject, its
 * channel, when it was sent and its delivery state, kept to the sources, channels, states, span of moments,
 * person and words in the recipient's name asked, each filter a condition of the list's query. It never gives
 * a message's address, and its text is given by the message's read. A post to a shared place belongs to
 * nobody, and is read on its broadcast or its task list.
 */
final readonly class ListMessages
{
    /**
     * @param  MessageQuery  $query  The messages.
     * @param  MessageResources  $resources  Their answers.
     * @param  PersonRepository  $people  The person asked for.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private MessageQuery $query,
        private MessageResources $resources,
        private PersonRepository $people,
        private DayRanges $ranges,
    ) {}

    /**
     * One page of the messages.
     *
     * @param  ListMessagesRequest  $request  The filters and the page.
     * @return Page<MessageRecord>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListMessagesRequest $request): Page|Refusal
    {
        $filter = $request->filter($this->ranges, $request->words());
        $personId = $request->personId();
        if ($personId !== null) {
            $person = $this->people->find($personId);
            if ($person === null) {
                return Page::empty($request->page());
            }
            $filter = $filter->forPerson($person->id);
        }
        $messages = $this->query->page($filter, $request->page());
        if ($messages instanceof Refusal) {
            return $messages;
        }

        return $messages->withItems($this->resources->rows($messages->items, Caller::of($request)));
    }
}
