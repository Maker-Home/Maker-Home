<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventRegistrationMessages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\RegistrationMessage;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationMessagesInclude;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the messages about a registration (docs/design.md EVT-46), the newest first: its thread between the
 * person's side and the instructors named on the class, each with who wrote it, what they were to the
 * registration then, how it arrived and its words. The person, a guardian, whoever registered them, the link
 * that manages it and an instructor named on the class read it, until the class's time for messages passes for
 * an instructor; a caller who views registrations reads every one, with the notices each message sent. The
 * registration's read gives the first page as its include `messages`, and this list goes on from its cursor.
 */
final readonly class ListEventRegistrationMessages
{
    /**
     * @param  RegistrationMessagesInclude  $messages  The messages, paged as the registration's include pages them.
     */
    public function __construct(private RegistrationMessagesInclude $messages) {}

    /**
     * One page of the messages.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return Page<RegistrationMessage>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Registration $eventRegistrationId): Page|Refusal
    {
        return $this->messages->page($eventRegistrationId, $request->page(), Caller::of($request));
    }
}
