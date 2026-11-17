<?php

declare(strict_types=1);

namespace App\Http\Requests\Blasts;

use App\Enums\Blasts\BlastChannel;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Services\Blasts\BlastWords;
use App\Support\Blasts\BlastLongVersion;
use App\Support\Notifications\SharedPlace;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Validation\Rule;

/**
 * What the blasts part's form requests share (docs/design.md MSG-4, D201): the shape of a blast's name, its
 * two versions, its channels, its lists and its shared places, each read from the request as typed values.
 * A version sent as null is cleared; one left out is left as it is.
 */
trait BlastFields
{
    /** The longest name of a blast. */
    private const int NAME_MAX = 200;

    /** The longest subject line. */
    private const int SUBJECT_MAX = 200;

    /** The longest body of the long version. */
    private const int BODY_MAX = 20000;

    /**
     * The longest short version: a text of it, with the blank line and the stop line it ends with
     * ({@see BlastWords::STOP_LINE}), is at most ten parts of a text, the 1,600 characters a text
     * transport takes.
     */
    private const int SHORT_MAX = 1600 - 2 - 24;

    /** The most shared places a blast is posted to. */
    private const int MOST_PLACES = 10;

    /**
     * The rules of every field but the name, each of which may be left out.
     *
     * @return array<string, list<mixed>>
     */
    private static function blastRules(): array
    {
        return [
            'channels' => ['sometimes', 'list', 'max:'.count(BlastChannel::cases())],
            'channels.*' => ['distinct', Rule::enum(BlastChannel::class)],
            'longVersion' => ['sometimes', 'nullable', 'array', 'min:1'],
            'longVersion.subject' => ['required_with:longVersion', 'string', 'min:1', 'max:'.self::SUBJECT_MAX, MailingListFields::LINE_PATTERN],
            'longVersion.body' => ['required_with:longVersion', 'string', 'min:1', 'max:'.self::BODY_MAX, MailingListFields::TEXT_PATTERN],
            'shortVersion' => ['sometimes', 'nullable', 'array', 'min:1'],
            'shortVersion.body' => ['required_with:shortVersion', 'string', 'min:1', 'max:'.self::SHORT_MAX, MailingListFields::TEXT_PATTERN],
            'lists' => ['sometimes', 'list', 'max:'.MailingListFields::MOST_LISTS],
            'lists.*' => ['string', 'distinct', MailingListFields::ID_PATTERN],
            'sharedPlaces' => ['sometimes', 'list', 'max:'.self::MOST_PLACES],
            'sharedPlaces.*' => ['array'],
            'sharedPlaces.*.pluginId' => ['required', 'string', MailingListFields::ID_PATTERN],
            'sharedPlaces.*.place' => ['required', 'string', 'min:1', 'max:200'],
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
    private function longVersionSent(): ?BlastLongVersion
    {
        $long = $this->validated('longVersion');

        return is_array($long) ? new BlastLongVersion((string) $long['subject'], (string) $long['body']) : null;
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
     * @return ?list<BlastChannel>
     */
    private function channelsSent(): ?array
    {
        $channels = $this->validated('channels');
        if (! is_array($channels)) {
            return null;
        }
        $named = array_map(static fn (mixed $channel): string => (string) $channel, $channels);

        return array_values(array_filter(BlastChannel::cases(), static fn (BlastChannel $channel): bool => in_array($channel->value, $named, true)));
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
     * The shared places sent; null where they were left out.
     *
     * @return ?list<SharedPlace>
     *
     * @throws \LogicException When a plugin id passed the rules and is not an id, which the rules prevent.
     */
    private function placesSent(): ?array
    {
        $places = $this->validated('sharedPlaces');
        if (! is_array($places)) {
            return null;
        }
        $read = [];
        foreach ($places as $place) {
            $place = (array) $place;
            $pluginId = PublicId::fromText((string) $place['pluginId']);
            if ($pluginId instanceof Refusal) {
                throw new \LogicException('A shared place\'s plugin id is checked by the rules.');
            }
            $read[] = new SharedPlace($pluginId, (string) $place['place']);
        }

        return $read;
    }
}
