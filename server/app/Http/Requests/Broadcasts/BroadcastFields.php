<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Broadcasts\BroadcastLongVersion;
use App\Support\Broadcasts\BroadcastWriting;
use App\Support\Notifications\TransportDestination;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Validation\Rule;

/**
 * What the broadcasts part's form requests share (docs/design.md MSG-4, D201): the shape of a broadcast's name, its
 * two versions, its channels, its lists and its destinations, each read from the request as typed values.
 * A version sent as null is cleared; one left out is left as it is.
 */
trait BroadcastFields
{
    /** The longest name of a broadcast. */
    private const int NAME_MAX = 200;

    /** The longest subject line. */
    private const int SUBJECT_MAX = 200;

    /** The longest body of the long version. */
    private const int BODY_MAX = 20000;

    /** The most destinations a broadcast is posted to. */
    private const int MOST_DESTINATIONS = 10;

    /**
     * The rules of every field but the name, each of which may be left out.
     *
     * @return array<string, list<mixed>>
     */
    private static function broadcastRules(): array
    {
        return [
            'channels' => ['sometimes', 'list', 'max:'.count(BroadcastChannel::cases())],
            'channels.*' => ['distinct', Rule::enum(BroadcastChannel::class)],
            'longVersion' => ['sometimes', 'nullable', 'array', 'min:1'],
            'longVersion.subject' => ['required_with:longVersion', 'string', 'min:1', 'max:'.self::SUBJECT_MAX, MailingListFields::LINE_PATTERN],
            'longVersion.body' => ['required_with:longVersion', 'string', 'min:1', 'max:'.self::BODY_MAX, MailingListFields::TEXT_PATTERN],
            'shortVersion' => ['sometimes', 'nullable', 'array', 'min:1'],
            'shortVersion.body' => ['required_with:shortVersion', 'string', 'min:1', 'max:'.BroadcastWriting::SHORT_MAX, MailingListFields::TEXT_PATTERN],
            'lists' => ['sometimes', 'list', 'max:'.MailingListFields::MOST_LISTS],
            'lists.*' => ['string', 'distinct', MailingListFields::ID_PATTERN],
            'destinations' => ['sometimes', 'list', 'max:'.self::MOST_DESTINATIONS],
            'destinations.*' => ['array'],
            'destinations.*.pluginId' => ['required', 'string', MailingListFields::ID_PATTERN],
            'destinations.*.destination' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The rule of the name.
     *
     * @return list<mixed>
     */
    private static function nameRule(): array
    {
        return ['string', 'min:1', 'max:'.self::NAME_MAX, MailingListFields::LINE_PATTERN];
    }

    /**
     * Whether a field was sent, null or not.
     *
     * @param  string  $field  The field.
     */
    private function sent(string $field): bool
    {
        return array_key_exists($field, $this->validated());
    }

    /**
     * The long version sent; null where it was sent as null or left out.
     */
    private function longVersionSent(): ?BroadcastLongVersion
    {
        $long = $this->validated('longVersion');

        return is_array($long) ? new BroadcastLongVersion((string) $long['subject'], (string) $long['body']) : null;
    }

    /**
     * The short version sent; null where it was sent as null or left out.
     */
    private function shortBodySent(): ?string
    {
        $short = $this->validated('shortVersion');

        return is_array($short) ? (string) $short['body'] : null;
    }

    /**
     * The channels sent, in their fixed order; null where they were left out.
     *
     * @return ?list<BroadcastChannel>
     */
    private function channelsSent(): ?array
    {
        $channels = $this->validated('channels');
        if (! is_array($channels)) {
            return null;
        }
        $named = array_map(static fn (mixed $channel): string => (string) $channel, $channels);

        return array_values(array_filter(BroadcastChannel::cases(), static fn (BroadcastChannel $channel): bool => in_array($channel->value, $named, true)));
    }

    /**
     * The lists sent; null where they were left out.
     *
     * @return ?list<string>
     */
    private function listsSent(): ?array
    {
        $lists = $this->validated('lists');

        return is_array($lists) ? array_values(array_map(static fn (mixed $id): string => (string) $id, $lists)) : null;
    }

    /**
     * The destinations sent; null where they were left out.
     *
     * @return ?list<TransportDestination>
     *
     * @throws \LogicException When a plugin id passed the rules and is not an id, which the rules prevent.
     */
    private function destinationsSent(): ?array
    {
        $destinations = $this->validated('destinations');
        if (! is_array($destinations)) {
            return null;
        }
        $read = [];
        foreach ($destinations as $destination) {
            $destination = (array) $destination;
            $pluginId = PublicId::fromText((string) $destination['pluginId']);
            if ($pluginId instanceof Refusal) {
                throw new \LogicException('A destination\'s plugin id is checked by the rules.');
            }
            $read[] = new TransportDestination($pluginId, (string) $destination['destination']);
        }

        return $read;
    }
}
