<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Resources\Messages\MessageRecord;
use App\Models\Notifications\Message;
use App\Services\Notifications\MessageResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read one message to a person, as it was sent (docs/design.md MSG-8, EVT-46): an admin opens it from a row of
 * the list of messages, and a person opens their own. It gives what a row gives and its text, each secret it
 * carried written as its name in brackets, or no text for a message whose content is not kept. A message of a
 * registration's thread names its registration, whose messages are read whole by their own list. A post to a
 * shared place belongs to nobody, and is answered as an id that names nothing.
 */
final readonly class ReadMessage
{
    /**
     * @param  MessageResources  $resources  The answer.
     */
    public function __construct(private MessageResources $resources) {}

    /**
     * The message.
     *
     * @param  Request  $request  The request, which carries who calls.
     * @param  Message  $messageId  The message the path named.
     */
    public function __invoke(Request $request, Message $messageId): MessageRecord
    {
        return $this->resources->one($messageId, Caller::of($request));
    }
}
