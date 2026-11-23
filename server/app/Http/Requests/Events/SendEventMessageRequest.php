<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Broadcasts\BroadcastFields;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Broadcasts\BroadcastLongVersion;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of a message to the people registered for an event (docs/design.md EVT-11, MSG-4): its subject
 * and body, held to the limits of a broadcast's long version, and the channels it goes by, at least one.
 */
#[Describes('The subject line, one line that is not blank.', field: 'subject')]
#[Describes('The body, plain text, sent as written.', field: 'body')]
#[Describes('The channels it goes by, each once, at least one: email.', field: 'channels')]
#[Example(['subject' => 'Bring safety glasses on Saturday', 'body' => 'We start at ten sharp. Wear closed-toe shoes.', 'channels' => ['email']])]
final class SendEventMessageRequest extends ApiRequest
{
    use BroadcastFields;

    /** The channels a message to an event's registrants goes by. */
    private const array CHANNELS = [BroadcastChannel::Email];

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'min:1', 'max:'.self::SUBJECT_MAX, MailingListFields::LINE_PATTERN],
            'body' => ['required', 'string', 'min:1', 'max:'.self::BODY_MAX, MailingListFields::TEXT_PATTERN],
            'channels' => ['required', 'list', 'min:1', 'max:'.count(self::CHANNELS)],
            'channels.*' => ['distinct', Rule::enum(BroadcastChannel::class)->only(self::CHANNELS)],
        ];
    }

    /**
     * The subject and body, as a broadcast's long version.
     */
    public function message(): BroadcastLongVersion
    {
        return new BroadcastLongVersion((string) $this->validated('subject'), (string) $this->validated('body'));
    }

    /**
     * The channels sent, in their fixed order.
     *
     * @return list<BroadcastChannel>
     */
    public function channels(): array
    {
        return $this->channelsSent() ?? [];
    }
}
