<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Http\Requests\ApiRequest;
use App\Support\Broadcasts\BroadcastChange;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;

/**
 * The input of changing a draft broadcast (MSG-4): only the fields sent are changed. A version
 * sent as null is cleared, and the channels, the lists and the destinations are each replaced whole.
 */
#[Example(['name' => 'May newsletter', 'channels' => ['email'], 'lists' => ['Jx4pS9mC']])]
#[MinimumFields(1)]
#[Describes('Only the fields sent are changed.')]
#[NamedInput('longVersion', 'broadcastLongVersionInput')]
#[NamedInput('shortVersion', 'broadcastShortVersionInput')]
#[NamedInput('destinations.*', 'transportDestinationInput')]
#[Describes('What the broadcast is called, for the admins; no recipient reads it.', field: 'name')]
#[Describes('The channels it goes by, each once, whole.', field: 'channels')]
#[Describes('The subject and body an email carries, plain text, sent as written; null clears it.', field: 'longVersion')]
#[Describes('The subject line, one line that is not blank.', field: 'longVersion.subject')]
#[Describes('The body, plain text.', field: 'longVersion.body')]
#[Describes('The body a text and a post to a destination carry, plain text, sent as written; null clears it.', field: 'shortVersion')]
#[Describes('The body, plain text.', field: 'shortVersion.body')]
#[Describes('The ids of the mailing lists it goes to, each once, whole. A list that is not on record, or was deleted, is refused with unknownReference.', field: 'lists')]
#[Describes('The destinations a post goes to, whole. A destination at no transport that posts to one is refused with unknownReference.', field: 'destinations')]
#[Describes('The message transport that reaches the destination.', field: 'destinations.*.pluginId')]
#[Describes('The transport\'s own name or id for the destination.', field: 'destinations.*.destination')]
final class ChangeBroadcastRequest extends ApiRequest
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
            'name' => ['sometimes', ...self::nameRule()],
            ...self::broadcastRules(),
        ];
    }

    /**
     * What changes.
     */
    public function change(): BroadcastChange
    {
        $name = $this->validated('name');

        return new BroadcastChange(
            is_string($name) ? $name : null,
            $this->sent('longVersion'),
            $this->longVersionSent(),
            $this->sent('shortVersion'),
            $this->shortBodySent(),
            $this->channelsSent(),
            $this->listsSent(),
            $this->destinationsSent(),
        );
    }
}
