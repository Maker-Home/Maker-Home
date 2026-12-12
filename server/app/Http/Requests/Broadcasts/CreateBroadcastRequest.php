<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Http\Requests\ApiRequest;
use App\Support\Broadcasts\BroadcastWriting;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;

/**
 * The input of making a broadcast (docs/design.md MSG-4, D201): its name, and as much of the rest as is written
 * so far. A broadcast is made a draft, and nothing is checked of whether it can be sent until its send is
 * ordered.
 */
#[NamedInput('longVersion', 'broadcastLongVersionInput')]
#[NamedInput('shortVersion', 'broadcastShortVersionInput')]
#[NamedInput('destinations.*', 'transportDestinationInput')]
#[Describes('What the broadcast is called, for the admins; no recipient reads it.', field: 'name')]
#[Describes('The channels it goes by, each once; none where it is left out.', field: 'channels')]
#[Describes('The subject and body an email carries, plain text, sent as written; null or left out while it is not written.', field: 'longVersion')]
#[Describes('The subject line, one line that is not blank.', field: 'longVersion.subject')]
#[Describes('The body, plain text.', field: 'longVersion.body')]
#[Describes('The body a text and a post to a destination carry, plain text, sent as written; null or left out while it is not written.', field: 'shortVersion')]
#[Describes('The body, plain text.', field: 'shortVersion.body')]
#[Describes('The ids of the mailing lists it goes to, each once; none where it is left out. A list that is not on record, or was deleted, is refused with unknownReference.', field: 'lists')]
#[Describes('The destinations a post goes to; none where it is left out. A destination at no transport that posts to one is refused with unknownReference.', field: 'destinations')]
#[Describes('The message transport that reaches the destination.', field: 'destinations.*.pluginId')]
#[Describes('The transport\'s own name or id for the destination.', field: 'destinations.*.destination')]
#[Example(['name' => 'Open house', 'channels' => ['email'], 'longVersion' => ['subject' => 'Come to the open house', 'body' => 'Doors open at six.'], 'lists' => ['Lm4QwX9sTr2VbN7kPz5HdY']])]
final class CreateBroadcastRequest extends ApiRequest
{
    use BroadcastFields;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', ...self::nameRule()],
            ...self::broadcastRules(),
        ];
    }

    /**
     * The broadcast asked for.
     */
    public function writing(): BroadcastWriting
    {
        return new BroadcastWriting(
            (string) $this->validated('name'),
            $this->longVersionSent(),
            $this->shortBodySent(),
            $this->channelsSent() ?? [],
            $this->listsSent() ?? [],
            $this->destinationsSent() ?? [],
        );
    }
}
